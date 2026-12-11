<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\BatchFeedback;
use App\Models\BatchSummary;
use App\Models\SystemSetting;
use App\Models\TrainingBatch;
use App\Models\TrainingUpload;
use App\Models\User;
use App\Services\OneDriveService;
use Carbon\Carbon;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\View\View;

class TrainingUploadController extends Controller
{
    public function __construct(protected OneDriveService $oneDrive)
    {
    }
    /**
     * Show the Evidence Upload Center for a batch.
     */
    public function index(TrainingBatch $batch): View
    {
        $this->authorize('view', $batch);

        $batch->load([
            'tier',
            'district',
            'block',
            'trainers',
            'uploads.uploader',
            'summary',
            'feedback',
            'reviews.reviewer',
        ]);

        $evidenceStatus = $batch->evidence_status;

        // Current operational upload limits
        $maxPhotoMb = (int)SystemSetting::get('max_photo_size_mb', 10);
        $maxVideoMb = (int)SystemSetting::get('max_video_size_mb', 100);
        $maxPdfMb = (int)SystemSetting::get('max_pdf_size_mb', 25);

        return view('evidence.index', compact('batch', 'evidenceStatus', 'maxPhotoMb', 'maxVideoMb', 'maxPdfMb'));
    }

    /**
     * Handle evidence file upload.
     */
    public function store(Request $request, TrainingBatch $batch): RedirectResponse
    {
        $this->authorize('uploadEvidence', $batch);

        /** @var User $user */
        $user = Auth::user();

        $validated = $request->validate([
            'evidence_type' => [
                'required',
                'in:attendance_sheet,photo_1,photo_2,video,feedback_forms,batch_completion_report,pre_assessment,post_assessment',
            ],
            'file' => ['required', 'file'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        // Enforce evidence locking: once an item is uploaded, it is locked against direct re-upload.
        // Changes or replacements must be done via the Edit action on that specific item.
        $existingUpload = TrainingUpload::where('training_batch_id', $batch->id)
            ->where('evidence_type', $validated['evidence_type'])
            ->where('is_valid', true)
            ->first();

        if ($existingUpload) {
            return back()->withErrors([
                'evidence_type' => "The evidence item '{$existingUpload->type_label}' has already been uploaded and is locked. If you want to change or replace this file, please click the 'Edit' button on this item in the table below.",
            ])->withInput();
        }

        $uploadedCount = TrainingUpload::where('training_batch_id', $batch->id)
            ->where('is_valid', true)
            ->count();

        $totalAllowed = count(TrainingUpload::ALL_TYPES);
        if ($uploadedCount >= $totalAllowed) {
            return back()->withErrors([
                'evidence_type' => "All {$totalAllowed} evidence items have already been uploaded for this batch and new uploads are locked. To replace any file, please use the 'Edit' button in the table below.",
            ])->withInput();
        }

        $file = $request->file('file');
        $evidenceType = $validated['evidence_type'];
        $originalName = $file->getClientOriginalName();
        $mimeType = $file->getMimeType();
        $fileSize = $file->getSize();

        // 1. Strict MIME type & size verification by type
        if ($validationError = $this->validateEvidenceFile($file, $evidenceType)) {
            return back()->withErrors(['file' => $validationError])->withInput();
        }

        // 2. Compute SHA-256 integrity hash
        $fileHash = hash_file('sha256', $file->getRealPath());

        // 3. Upload directly to OneDrive: osdp/district/tier/(block if gp or block)/batch/file_type/file
        $extension = $file->getClientOriginalExtension() ?: 'bin';
        $onedriveFolder = $this->buildOneDriveFolder($batch, $evidenceType);
        $filename = $this->sanitizeFilename($originalName, $extension);

        try {
            $uploadResult = $this->oneDrive->uploadDirect($file, $onedriveFolder, $filename, false);
        } catch (HttpResponseException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('OneDrive evidence upload failed', [
                'batch_id' => $batch->id,
                'evidence_type' => $evidenceType,
                'error' => $e->getMessage(),
            ]);

            return back()->withErrors([
                'file' => 'Upload failed. Please check your internet connection and try again.',
            ])->withInput();
        }

        $storagePath = $uploadResult['path'];

        DB::transaction(function () use ($batch, $evidenceType, $originalName, $storagePath, $mimeType, $fileSize, $fileHash, $user, $validated) {
            // Check existing upload of same type to calculate versioning
            $latest = TrainingUpload::where('training_batch_id', $batch->id)
                ->where('evidence_type', $evidenceType)
                ->latest('version')
                ->first();

            $nextVersion = $latest ? ($latest->version + 1) : 1;

            // Invalidate prior versions if any
            if ($latest) {
                $latest->update(['is_valid' => false]);
            }

            $upload = TrainingUpload::create([
                'training_batch_id' => $batch->id,
                'evidence_type' => $evidenceType,
                'original_filename' => $originalName,
                'file_path' => $storagePath,
                'mime_type' => $mimeType,
                'file_size_bytes' => $fileSize,
                'file_hash' => $fileHash,
                'uploaded_by' => $user->id,
                'version' => $nextVersion,
                'is_valid' => true,
                'remarks' => $validated['remarks'] ?? null,
            ]);

            AuditLog::record('evidence_uploaded', $upload, null, [
                'batch_id' => $batch->id,
                'evidence_type' => $evidenceType,
                'file_name' => $originalName,
                'version' => $nextVersion,
            ]);
        });

        return back()->with('status', 'Evidence file uploaded successfully!');
    }

    /**
     * Update an existing evidence upload (replace file, update evidence type, or edit remarks).
     */
    public function update(Request $request, TrainingUpload $upload): RedirectResponse
    {
        $this->authorize('update', $upload);

        $batch = $upload->batch;

        $validated = $request->validate([
            'evidence_type' => [
                'required',
                'in:attendance_sheet,photo_1,photo_2,video,feedback_forms,batch_completion_report,pre_assessment,post_assessment',
            ],
            'file' => ['nullable', 'file'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $newType = $validated['evidence_type'];
        $oldAttributes = $upload->only(['evidence_type', 'original_filename', 'file_size_bytes', 'remarks', 'version']);

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $originalName = $file->getClientOriginalName();
            $mimeType = $file->getMimeType();
            $fileSize = $file->getSize();

            // Strict MIME type & size verification by type
            if ($validationError = $this->validateEvidenceFile($file, $newType)) {
                return back()->withErrors(['file' => $validationError])->withInput();
            }

            // Compute SHA-256 integrity hash
            $fileHash = hash_file('sha256', $file->getRealPath());

            // Upload new file directly to OneDrive
            $extension = $file->getClientOriginalExtension() ?: 'bin';
            $onedriveFolder = $this->buildOneDriveFolder($batch, $newType);
            $filename = $this->sanitizeFilename($originalName, $extension);

            try {
                $uploadResult = $this->oneDrive->uploadDirect($file, $onedriveFolder, $filename, false);
            } catch (HttpResponseException $e) {
                throw $e;
            } catch (\Throwable $e) {
                Log::error('OneDrive evidence replacement failed', [
                    'upload_id' => $upload->id,
                    'batch_id' => $batch->id,
                    'evidence_type' => $newType,
                    'error' => $e->getMessage(),
                ]);

                return back()->withErrors([
                    'file' => 'Upload failed. Please check your internet connection and try again.',
                ])->withInput();
            }

            $storagePath = $uploadResult['path'];

            // Clean up old file if path changed (supports both legacy local files and OneDrive files)
            if ($upload->file_path && $upload->file_path !== $storagePath) {
                if (Storage::disk('evidence')->exists($upload->file_path)) {
                    Storage::disk('evidence')->delete($upload->file_path);
                } else {
                    try {
                        $this->oneDrive->deleteFile($upload->file_path);
                    } catch (\Throwable $e) {
                        Log::warning('Could not delete previous OneDrive evidence file', [
                            'upload_id' => $upload->id,
                            'old_path' => $upload->file_path,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }

            // If switching evidence type to another type, deactivate any existing upload of that target type
            if ($newType !== $upload->evidence_type) {
                TrainingUpload::where('training_batch_id', $batch->id)
                    ->where('evidence_type', $newType)
                    ->where('id', '!=', $upload->id)
                    ->update(['is_valid' => false]);
            }

            $upload->update([
                'evidence_type' => $newType,
                'original_filename' => $originalName,
                'file_path' => $storagePath,
                'mime_type' => $mimeType,
                'file_size_bytes' => $fileSize,
                'file_hash' => $fileHash,
                'version' => $upload->version + 1,
                'remarks' => $validated['remarks'] ?? null,
                'is_valid' => true,
            ]);
        } else {
            // If switching evidence type without new file, deactivate any conflicting upload of that target type
            if ($newType !== $upload->evidence_type) {
                TrainingUpload::where('training_batch_id', $batch->id)
                    ->where('evidence_type', $newType)
                    ->where('id', '!=', $upload->id)
                    ->update(['is_valid' => false]);
            }

            $upload->update([
                'evidence_type' => $newType,
                'remarks' => $validated['remarks'] ?? null,
            ]);
        }

        AuditLog::record('evidence_updated', $upload, $oldAttributes, [
            'batch_id' => $batch->id,
            'evidence_type' => $upload->evidence_type,
            'file_name' => $upload->original_filename,
            'version' => $upload->version,
            'file_replaced' => $request->hasFile('file'),
        ]);

        return back()->with('status', 'Evidence item updated successfully!');
    }

    /**
     * Securely download or stream evidence file from OneDrive (or legacy local storage).
     */
    public function download(TrainingUpload $upload): StreamedResponse|HttpResponse|RedirectResponse
    {
        $this->authorize('download', $upload);

        $disk = Storage::disk('evidence');
        if ($upload->file_path && $disk->exists($upload->file_path)) {
            AuditLog::record('evidence_downloaded', $upload, null, [
                'file_name' => $upload->original_filename,
                'evidence_type' => $upload->evidence_type,
            ]);

            return $disk->response($upload->file_path, $upload->original_filename);
        }

        try {
            $remoteResponse = $this->oneDrive->downloadFile($upload->file_path);
        } catch (HttpResponseException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('OneDrive evidence download failed', [
                'upload_id' => $upload->id,
                'file_path' => $upload->file_path,
                'error' => $e->getMessage(),
            ]);

            return back()->withErrors([
                'file' => 'Download failed. Please check your internet connection and try again.',
            ]);
        }

        AuditLog::record('evidence_downloaded', $upload, null, [
            'file_name' => $upload->original_filename,
            'evidence_type' => $upload->evidence_type,
        ]);

        return response($remoteResponse->body(), 200, [
            'Content-Type' => $upload->mime_type ?: $remoteResponse->header('Content-Type', 'application/octet-stream'),
            'Content-Disposition' => 'inline; filename="' . addslashes($upload->original_filename) . '"',
        ]);
    }

    /**
     * Create a OneDrive upload session URL for direct browser-to-OneDrive upload.
     */
    public function createUploadSession(Request $request, TrainingBatch $batch): JsonResponse
    {
        $this->authorize('uploadEvidence', $batch);

        $validated = $request->validate([
            'evidence_type' => [
                'required',
                'in:attendance_sheet,photo_1,photo_2,video,feedback_forms,batch_completion_report,pre_assessment,post_assessment',
            ],
            'original_filename' => ['required', 'string', 'max:255'],
            'mime_type' => ['nullable', 'string', 'max:100'],
            'file_size' => ['required', 'integer', 'min:1'],
        ]);

        $evidenceType = $validated['evidence_type'];

        $existingUpload = TrainingUpload::where('training_batch_id', $batch->id)
            ->where('evidence_type', $evidenceType)
            ->where('is_valid', true)
            ->first();

        if ($existingUpload) {
            return response()->json([
                'message' => "The evidence item '{$existingUpload->type_label}' has already been uploaded and is locked.",
            ], 422);
        }

        $uploadedCount = TrainingUpload::where('training_batch_id', $batch->id)
            ->where('is_valid', true)
            ->count();

        $totalAllowed = count(TrainingUpload::ALL_TYPES);
        if ($uploadedCount >= $totalAllowed) {
            return response()->json([
                'message' => "All {$totalAllowed} evidence items have already been uploaded for this batch.",
            ], 422);
        }

        $mimeType = $this->resolveMimeType($validated['mime_type'] ?? '', $validated['original_filename']);
        if ($error = $this->validateEvidenceMetadata($evidenceType, $mimeType, (int) $validated['file_size'])) {
            return response()->json(['message' => $error], 422);
        }

        $extension = pathinfo($validated['original_filename'], PATHINFO_EXTENSION) ?: 'bin';
        $onedriveFolder = $this->buildOneDriveFolder($batch, $evidenceType);
        $filename = $this->sanitizeFilename($validated['original_filename'], $extension);

        try {
            $session = $this->oneDrive->createUploadSession($onedriveFolder, $filename);
        } catch (\Throwable $e) {
            Log::error('OneDrive upload session failed', [
                'batch_id' => $batch->id,
                'evidence_type' => $evidenceType,
                'error' => $e->getMessage(),
            ]);

            $isAuthError = str_contains($e->getMessage(), 'not connected') || str_contains($e->getMessage(), 're-authenticate');
            return response()->json([
                'message' => $isAuthError
                    ? 'OneDrive is not connected. Please reconnect and try again.'
                    : 'Upload failed. Please check your internet connection and try again.',
                'redirect' => $isAuthError ? url('/onedrive/login') : null,
            ], $isAuthError ? 401 : 500);
        }

        return response()->json([
            'uploadUrl' => $session['uploadUrl'],
            'path' => $session['path'],
            'mime_type' => $mimeType,
        ]);
    }

    /**
     * Record a completed direct browser-to-OneDrive evidence upload.
     */
    public function completeDirectUpload(Request $request, TrainingBatch $batch): JsonResponse
    {
        $this->authorize('uploadEvidence', $batch);

        /** @var User $user */
        $user = Auth::user();

        $validated = $request->validate([
            'evidence_type' => [
                'required',
                'in:attendance_sheet,photo_1,photo_2,video,feedback_forms,batch_completion_report,pre_assessment,post_assessment',
            ],
            'original_filename' => ['required', 'string', 'max:255'],
            'file_path' => ['required', 'string', 'max:500'],
            'mime_type' => ['required', 'string', 'max:100'],
            'file_size' => ['required', 'integer', 'min:1'],
            'file_hash' => ['nullable', 'string', 'max:64'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $evidenceType = $validated['evidence_type'];
        $expectedPrefix = $this->buildOneDriveFolder($batch, $evidenceType) . '/';
        if (!str_starts_with($validated['file_path'], $expectedPrefix)) {
            return response()->json(['message' => 'Invalid OneDrive file path for this batch.'], 422);
        }

        DB::transaction(function () use ($batch, $evidenceType, $validated, $user) {
            $latest = TrainingUpload::where('training_batch_id', $batch->id)
                ->where('evidence_type', $evidenceType)
                ->latest('version')
                ->first();

            $nextVersion = $latest ? ($latest->version + 1) : 1;
            if ($latest) {
                $latest->update(['is_valid' => false]);
            }

            $upload = TrainingUpload::create([
                'training_batch_id' => $batch->id,
                'evidence_type' => $evidenceType,
                'original_filename' => $validated['original_filename'],
                'file_path' => $validated['file_path'],
                'mime_type' => $validated['mime_type'],
                'file_size_bytes' => (int) $validated['file_size'],
                'file_hash' => $validated['file_hash'] ?? null,
                'uploaded_by' => $user->id,
                'version' => $nextVersion,
                'is_valid' => true,
                'remarks' => $validated['remarks'] ?? null,
            ]);

            AuditLog::record('evidence_uploaded', $upload, null, [
                'batch_id' => $batch->id,
                'evidence_type' => $evidenceType,
                'file_name' => $validated['original_filename'],
                'version' => $nextVersion,
            ]);
        });

        session()->flash('status', 'Evidence file uploaded successfully!');

        return response()->json(['success' => true]);
    }

    /**
     * Create a OneDrive upload session URL for replacing an existing evidence file directly from the browser.
     */
    public function createReplaceUploadSession(Request $request, TrainingUpload $upload): JsonResponse
    {
        $this->authorize('update', $upload);

        $validated = $request->validate([
            'evidence_type' => [
                'required',
                'in:attendance_sheet,photo_1,photo_2,video,feedback_forms,batch_completion_report,pre_assessment,post_assessment',
            ],
            'original_filename' => ['required', 'string', 'max:255'],
            'mime_type' => ['nullable', 'string', 'max:100'],
            'file_size' => ['required', 'integer', 'min:1'],
        ]);

        $newType = $validated['evidence_type'];
        $mimeType = $this->resolveMimeType($validated['mime_type'] ?? '', $validated['original_filename']);
        if ($error = $this->validateEvidenceMetadata($newType, $mimeType, (int) $validated['file_size'])) {
            return response()->json(['message' => $error], 422);
        }

        $extension = pathinfo($validated['original_filename'], PATHINFO_EXTENSION) ?: 'bin';
        $onedriveFolder = $this->buildOneDriveFolder($upload->batch, $newType);
        $filename = $this->sanitizeFilename($validated['original_filename'], $extension);

        try {
            $session = $this->oneDrive->createUploadSession($onedriveFolder, $filename);
        } catch (\Throwable $e) {
            Log::error('OneDrive replace upload session failed', [
                'upload_id' => $upload->id,
                'evidence_type' => $newType,
                'error' => $e->getMessage(),
            ]);

            $isAuthError = str_contains($e->getMessage(), 'not connected') || str_contains($e->getMessage(), 're-authenticate');
            return response()->json([
                'message' => $isAuthError
                    ? 'OneDrive is not connected. Please reconnect and try again.'
                    : 'Upload failed. Please check your internet connection and try again.',
                'redirect' => $isAuthError ? url('/onedrive/login') : null,
            ], $isAuthError ? 401 : 500);
        }

        return response()->json([
            'uploadUrl' => $session['uploadUrl'],
            'path' => $session['path'],
            'mime_type' => $mimeType,
        ]);
    }

    /**
     * Record a completed direct browser-to-OneDrive replacement upload.
     */
    public function completeDirectReplace(Request $request, TrainingUpload $upload): JsonResponse
    {
        $this->authorize('update', $upload);

        $batch = $upload->batch;

        $validated = $request->validate([
            'evidence_type' => [
                'required',
                'in:attendance_sheet,photo_1,photo_2,video,feedback_forms,batch_completion_report,pre_assessment,post_assessment',
            ],
            'original_filename' => ['required', 'string', 'max:255'],
            'file_path' => ['required', 'string', 'max:500'],
            'mime_type' => ['required', 'string', 'max:100'],
            'file_size' => ['required', 'integer', 'min:1'],
            'file_hash' => ['nullable', 'string', 'max:64'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $newType = $validated['evidence_type'];
        $expectedPrefix = $this->buildOneDriveFolder($batch, $newType) . '/';
        if (!str_starts_with($validated['file_path'], $expectedPrefix)) {
            return response()->json(['message' => 'Invalid OneDrive file path for this batch.'], 422);
        }

        $oldAttributes = $upload->only(['evidence_type', 'original_filename', 'file_size_bytes', 'remarks', 'version']);

        if ($upload->file_path && $upload->file_path !== $validated['file_path']) {
            if (Storage::disk('evidence')->exists($upload->file_path)) {
                Storage::disk('evidence')->delete($upload->file_path);
            } else {
                try {
                    $this->oneDrive->deleteFile($upload->file_path);
                } catch (\Throwable $e) {
                    Log::warning('Could not delete previous OneDrive evidence file', [
                        'upload_id' => $upload->id,
                        'old_path' => $upload->file_path,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        if ($newType !== $upload->evidence_type) {
            TrainingUpload::where('training_batch_id', $batch->id)
                ->where('evidence_type', $newType)
                ->where('id', '!=', $upload->id)
                ->update(['is_valid' => false]);
        }

        $upload->update([
            'evidence_type' => $newType,
            'original_filename' => $validated['original_filename'],
            'file_path' => $validated['file_path'],
            'mime_type' => $validated['mime_type'],
            'file_size_bytes' => (int) $validated['file_size'],
            'file_hash' => $validated['file_hash'] ?? null,
            'version' => $upload->version + 1,
            'remarks' => $validated['remarks'] ?? null,
            'is_valid' => true,
        ]);

        AuditLog::record('evidence_updated', $upload, $oldAttributes, [
            'batch_id' => $batch->id,
            'evidence_type' => $upload->evidence_type,
            'file_name' => $upload->original_filename,
            'version' => $upload->version,
            'file_replaced' => true,
        ]);

        session()->flash('status', 'Evidence item updated successfully!');

        return response()->json(['success' => true]);
    }

    /**
     * Validate evidence file MIME type and size against system settings.
     */
    private function validateEvidenceFile(UploadedFile $file, string $evidenceType): ?string
    {
        return $this->validateEvidenceMetadata(
            $evidenceType,
            (string) $file->getMimeType(),
            (int) $file->getSize()
        );
    }

    /**
     * Validate evidence metadata (MIME type and file size) against system settings.
     */
    private function validateEvidenceMetadata(string $evidenceType, string $mimeType, int $fileSize): ?string
    {
        $maxPhotoBytes = (int)SystemSetting::get('max_photo_size_mb', 10) * 1024 * 1024;
        $maxVideoBytes = (int)SystemSetting::get('max_video_size_mb', 100) * 1024 * 1024;
        $maxPdfBytes = (int)SystemSetting::get('max_pdf_size_mb', 25) * 1024 * 1024;

        if (in_array($evidenceType, ['photo_1', 'photo_2'], true)) {
            if (!in_array($mimeType, ['image/jpeg', 'image/png', 'image/jpg'], true)) {
                return 'Photographs must be valid JPEG or PNG images.';
            }
            if ($fileSize > $maxPhotoBytes) {
                return 'Photo size exceeds the maximum limit of ' . SystemSetting::get('max_photo_size_mb', 10) . ' MB.';
            }
            return null;
        }

        if ($evidenceType === 'video') {
            if (!in_array($mimeType, ['video/mp4', 'video/quicktime', 'video/x-msvideo'], true)) {
                return 'Video recording must be a valid MP4 video clip.';
            }
            if ($fileSize > $maxVideoBytes) {
                return 'Video size exceeds the maximum limit of ' . SystemSetting::get('max_video_size_mb', 100) . ' MB.';
            }
            return null;
        }

        if (!in_array($mimeType, ['application/pdf'], true)) {
            return 'Document must be a valid PDF file (.pdf).';
        }
        if ($fileSize > $maxPdfBytes) {
            return 'Document size exceeds the maximum limit of ' . SystemSetting::get('max_pdf_size_mb', 25) . ' MB.';
        }

        return null;
    }

    /**
     * Infer a MIME type from the filename extension when the browser omits it.
     */
    private function resolveMimeType(string $mimeType, string $filename): string
    {
        if ($mimeType !== '' && $mimeType !== 'application/octet-stream') {
            return $mimeType;
        }

        return match (strtolower(pathinfo($filename, PATHINFO_EXTENSION))) {
            'pdf' => 'application/pdf',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'mp4' => 'video/mp4',
            'mov' => 'video/quicktime',
            'avi' => 'video/x-msvideo',
            default => $mimeType ?: 'application/octet-stream',
        };
    }

    /**
     * Build OneDrive folder path:
     * osdp/{district}/{tier type}/(if gp or block tier then /{block})/{batch name}/{file type}
     */
    private function buildOneDriveFolder(TrainingBatch $batch, string $evidenceType): string
    {
        $batch->loadMissing(['district', 'tier', 'block']);

        $segments = [
            'osdp',
            $this->sanitizePathSegment($batch->district?->name ?? 'State Level'),
            $this->sanitizePathSegment($batch->tier?->name ?? 'General'),
        ];

        $tierCode = $batch->tier?->code;
        if (in_array($tierCode, ['block', 'gram_panchayat'], true) && $batch->block) {
            $segments[] = $this->sanitizePathSegment($batch->block->name);
        }

        $segments[] = $this->sanitizePathSegment($batch->batch_code ?: ('batch_' . $batch->id));
        $segments[] = $this->sanitizePathSegment($evidenceType);

        return implode('/', array_filter($segments, fn ($segment) => $segment !== ''));
    }

    /**
     * Sanitize a OneDrive folder segment by removing invalid characters.
     */
    private function sanitizePathSegment(string $segment): string
    {
        $cleaned = preg_replace('/[\\\\\/:\*\?"<>\|]+/', '_', $segment);
        $cleaned = preg_replace('/\s+/', ' ', (string) $cleaned);
        $cleaned = trim((string) $cleaned, " .\t\n\r\0\x0B");

        return $cleaned !== '' ? $cleaned : 'unknown';
    }

    /**
     * Sanitize an uploaded filename for OneDrive while preserving its extension.
     */
    private function sanitizeFilename(string $originalName, string $fallbackExtension): string
    {
        $cleaned = preg_replace('/[\\\\\/:\*\?"<>\|]+/', '_', $originalName);
        $cleaned = trim((string) $cleaned, " \t\n\r\0\x0B");

        if ($cleaned === '' || $cleaned === '.' || $cleaned === '..') {
            return Str::uuid()->toString() . '.' . $fallbackExtension;
        }

        return $cleaned;
    }

    /**
     * Delete/Invalidate evidence upload.
     */
    public function destroy(TrainingUpload $upload): RedirectResponse
    {
        $this->authorize('delete', $upload);

        $batch = $upload->batch;
        $upload->update(['is_valid' => false]);
        $upload->delete();

        AuditLog::record('evidence_deleted', $upload, ['is_valid' => true], ['is_valid' => false]);

        return back()->with('status', 'Evidence file removed successfully.');
    }

    /**
     * Save Form 3 Part C Training Summary.
     */
    public function saveSummary(Request $request, TrainingBatch $batch): RedirectResponse
    {
        $this->authorize('manageSummary', $batch);

        $validated = $request->validate([
            'registered_count' => ['required', 'integer', 'min:0'],
            'present_count' => ['required', 'integer', 'min:0'],
            'feedback_forms_received' => ['required', 'integer', 'min:0'],
            'actual_start_time' => ['nullable'],
            'actual_end_time' => ['nullable'],
            'pre_post_assessment_done' => ['nullable'],
            'what_went_well' => ['nullable', 'string', 'max:1000'],
            'problems_faced' => ['nullable', 'string', 'max:1000'],
            'follow_up_actions' => ['nullable', 'string', 'max:1000'],
            'submitted_by_name' => ['nullable', 'string', 'max:255'],
        ]);

        BatchSummary::updateOrCreate(
            ['training_batch_id' => $batch->id],
            [
                'registered_count' => $validated['registered_count'],
                'present_count' => $validated['present_count'],
                'feedback_forms_received' => $validated['feedback_forms_received'],
                'actual_start_time' => $validated['actual_start_time'] ?? null,
                'actual_end_time' => $validated['actual_end_time'] ?? null,
                'pre_post_assessment_done' => isset($validated['pre_post_assessment_done']),
                'what_went_well' => $validated['what_went_well'] ?? null,
                'problems_faced' => $validated['problems_faced'] ?? null,
                'follow_up_actions' => $validated['follow_up_actions'] ?? null,
                'submitted_by_name' => $validated['submitted_by_name'] ?? Auth::user()->name,
            ]
        );

        // Sync batch present counts
        $batch->update([
            'actual_start_time' => $validated['actual_start_time'] ?? $batch->actual_start_time,
            'actual_end_time' => $validated['actual_end_time'] ?? $batch->actual_end_time,
            'registered_participants' => $validated['registered_count'],
            'present_participants' => $validated['present_count'],
        ]);

        return back()->with('status', 'Form 3 Training Summary saved successfully.');
    }

    /**
     * Save Form 1 Feedback Metrics.
     */
    public function saveFeedback(Request $request, TrainingBatch $batch): RedirectResponse
    {
        $this->authorize('manageSummary', $batch);

        $validated = $request->validate([
            'q1_clarity_avg' => ['required', 'numeric', 'min:1', 'max:5'],
            'q2_knowledge_avg' => ['required', 'numeric', 'min:1', 'max:5'],
            'q3_relevance_avg' => ['required', 'numeric', 'min:1', 'max:5'],
            'q4_handbook_avg' => ['required', 'numeric', 'min:1', 'max:5'],
            'q5_overall_avg' => ['required', 'numeric', 'min:1', 'max:5'],
            'total_forms_analyzed' => ['required', 'integer', 'min:1'],
            'qualitative_highlights' => ['nullable', 'string', 'max:1000'],
            'improvement_suggestions' => ['nullable', 'string', 'max:1000'],
            'comments_suggestions' => ['nullable', 'string', 'max:3000'],
        ]);

        if ($request->has('comments_suggestions') || $request->has('qualitative_highlights') || $request->has('improvement_suggestions')) {
            $comments = $request->input('comments_suggestions');
            if (empty($comments)) {
                $parts = array_filter([
                    $validated['qualitative_highlights'] ?? null,
                    $validated['improvement_suggestions'] ?? null,
                ]);
                $comments = !empty($parts) ? implode("\n", $parts) : null;
            }
            $validated['comments_suggestions'] = $comments;
        }

        BatchFeedback::updateOrCreate(
            ['training_batch_id' => $batch->id],
            $validated
        );

        return back()->with('status', 'Form 1 Participant Feedback summary saved successfully.');
    }
}
