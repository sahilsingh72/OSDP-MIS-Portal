<?php

namespace Tests\Feature;

use App\Models\BatchParticipant;
use App\Models\Participant;
use App\Models\TrainingBatch;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ParticipantBatchCapacityLimitTest extends TestCase
{
    use DatabaseTransactions;

    protected function createTestExcelFile(array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        $sheet->fromArray([[
            'Participant Name',
            'Designation',
            'Office / Gram Panchayat',
            'Department',
            'Mobile No',
            'Email ID',
        ]], null, 'A1');
        $sheet->fromArray($rows, null, 'A2');

        $tempPath = tempnam(sys_get_temp_dir(), 'cap_test_') . '.xlsx';
        $writer = new Xlsx($spreadsheet);
        $writer->save($tempPath);

        return new UploadedFile(
            $tempPath,
            'participants.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );
    }

    public function test_single_participant_add_is_blocked_when_batch_reaches_capacity(): void
    {
        $admin = User::where('email', 'admin@osdp.gov.in')->first();
        $batch = TrainingBatch::first();
        $this->assertNotNull($admin);
        $this->assertNotNull($batch);

        $currentEnrolled = $batch->activeBatchParticipants()->count();
        $batch->update(['planned_participants' => $currentEnrolled + 1]);

        // First add fills the last remaining slot
        $okResponse = $this->actingAs($admin)->post('/participants', [
            'name' => 'Capacity Slot One',
            'designation' => 'Officer',
            'office_name' => 'Block Office',
            'department' => 'Revenue',
            'phone' => '9876543001',
            'email' => 'cap.slot1@example.com',
            'batch_id' => $batch->id,
        ]);
        $okResponse->assertRedirect();
        $okResponse->assertSessionHas('status');
        $this->assertDatabaseHas('participants', ['email' => 'cap.slot1@example.com']);

        // Second add exceeds capacity and must be blocked without creating Participant
        $failResponse = $this->actingAs($admin)->post('/participants', [
            'name' => 'Capacity Overflow',
            'designation' => 'Officer',
            'office_name' => 'Block Office',
            'department' => 'Revenue',
            'phone' => '9876543002',
            'email' => 'cap.overflow@example.com',
            'batch_id' => $batch->id,
        ]);
        $failResponse->assertSessionHasErrors('batch_id');
        $this->assertDatabaseMissing('participants', ['email' => 'cap.overflow@example.com']);
    }

    public function test_soft_deleting_participant_frees_slot_for_new_single_add(): void
    {
        $admin = User::where('email', 'admin@osdp.gov.in')->first();
        $batch = TrainingBatch::first();
        $this->assertNotNull($admin);
        $this->assertNotNull($batch);

        $currentEnrolled = $batch->activeBatchParticipants()->count();
        $batch->update(['planned_participants' => $currentEnrolled + 1]);

        $this->actingAs($admin)->post('/participants', [
            'name' => 'Temp Participant',
            'designation' => 'Officer',
            'office_name' => 'Block Office',
            'department' => 'Revenue',
            'phone' => '9876543011',
            'email' => 'cap.temp@example.com',
            'batch_id' => $batch->id,
        ])->assertSessionHas('status');

        $temp = Participant::where('email', 'cap.temp@example.com')->firstOrFail();
        $temp->delete();

        $this->actingAs($admin)->post('/participants', [
            'name' => 'Replacement Participant',
            'designation' => 'Officer',
            'office_name' => 'Block Office',
            'department' => 'Revenue',
            'phone' => '9876543012',
            'email' => 'cap.replacement@example.com',
            'batch_id' => $batch->id,
        ])->assertSessionHas('status');

        $this->assertDatabaseHas('participants', ['email' => 'cap.replacement@example.com']);
    }

    public function test_bulk_upload_imports_only_up_to_remaining_batch_capacity(): void
    {
        $admin = User::where('email', 'admin@osdp.gov.in')->first();
        $batch = TrainingBatch::first();
        $this->assertNotNull($admin);
        $this->assertNotNull($batch);

        $currentEnrolled = $batch->activeBatchParticipants()->count();
        $batch->update(['planned_participants' => $currentEnrolled + 2]);

        $file = $this->createTestExcelFile([
            ['Bulk One', 'PEO', 'GP A', 'PR&DW', '9876543101', 'bulk.cap1@example.com'],
            ['Bulk Two', 'PEO', 'GP B', 'PR&DW', '9876543102', 'bulk.cap2@example.com'],
            ['Bulk Three', 'PEO', 'GP C', 'PR&DW', '9876543103', 'bulk.cap3@example.com'],
        ]);

        $response = $this->actingAs($admin)->post('/participants/import', [
            'batch_id' => $batch->id,
            'file' => $file,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('status');
        $response->assertSessionHas('import_errors');

        $this->assertDatabaseHas('participants', ['email' => 'bulk.cap1@example.com']);
        $this->assertDatabaseHas('participants', ['email' => 'bulk.cap2@example.com']);
        $this->assertDatabaseMissing('participants', ['email' => 'bulk.cap3@example.com']);
        $this->assertEquals($currentEnrolled + 2, $batch->fresh()->activeBatchParticipants()->count());
    }

    public function test_bulk_upload_is_rejected_when_batch_is_already_full(): void
    {
        $admin = User::where('email', 'admin@osdp.gov.in')->first();
        $batch = TrainingBatch::first();
        $this->assertNotNull($admin);
        $this->assertNotNull($batch);

        $currentEnrolled = $batch->activeBatchParticipants()->count();
        $batch->update(['planned_participants' => max(1, $currentEnrolled)]);

        if ($currentEnrolled === 0) {
            $p = Participant::create([
                'name' => 'Initial Occupant',
                'designation' => 'Officer',
                'department' => 'Revenue',
                'office_name' => 'Block Office',
                'phone_masked' => '9876543200',
                'email' => 'cap.occupant@example.com',
                'is_active' => true,
                'created_by' => $admin->id,
            ]);
            BatchParticipant::create([
                'training_batch_id' => $batch->id,
                'participant_id' => $p->id,
                'serial_number' => 1,
            ]);
        }

        $file = $this->createTestExcelFile([
            ['Overflow Bulk', 'PEO', 'GP D', 'PR&DW', '9876543201', 'bulk.full@example.com'],
        ]);

        $response = $this->actingAs($admin)->post('/participants/import', [
            'batch_id' => $batch->id,
            'file' => $file,
        ]);

        $response->assertSessionHasErrors('file');
        $this->assertDatabaseMissing('participants', ['email' => 'bulk.full@example.com']);
    }

    public function test_restoring_soft_deleted_participant_is_blocked_when_batch_is_at_capacity(): void
    {
        $admin = User::where('email', 'admin@osdp.gov.in')->first();
        $batch = TrainingBatch::first();
        $this->assertNotNull($admin);
        $this->assertNotNull($batch);

        $currentEnrolled = $batch->activeBatchParticipants()->count();
        $batch->update(['planned_participants' => $currentEnrolled + 1]);

        // Add one participant and soft-delete it
        $this->actingAs($admin)->post('/participants', [
            'name' => 'Soft Deleted Trainee',
            'designation' => 'Officer',
            'office_name' => 'Block Office',
            'department' => 'Revenue',
            'phone' => '9876543301',
            'email' => 'cap.trashed@example.com',
            'batch_id' => $batch->id,
        ])->assertSessionHas('status');

        $trashed = Participant::where('email', 'cap.trashed@example.com')->firstOrFail();
        $trashed->delete();

        // Fill the freed slot with another participant
        $this->actingAs($admin)->post('/participants', [
            'name' => 'Active Replacement',
            'designation' => 'Officer',
            'office_name' => 'Block Office',
            'department' => 'Revenue',
            'phone' => '9876543302',
            'email' => 'cap.active@example.com',
            'batch_id' => $batch->id,
        ])->assertSessionHas('status');

        // Attempting to restore the trashed participant must be blocked
        $restoreResponse = $this->actingAs($admin)->post("/participants/{$trashed->id}/restore");
        $restoreResponse->assertSessionHasErrors('restore');
        $this->assertSoftDeleted('participants', ['id' => $trashed->id]);
        $this->assertEquals($currentEnrolled + 1, $batch->fresh()->activeBatchParticipants()->count());
    }

    public function test_updating_participant_batch_is_blocked_when_target_batch_is_full(): void
    {
        $admin = User::where('email', 'admin@osdp.gov.in')->first();
        $batches = TrainingBatch::take(2)->get();
        $this->assertCount(2, $batches);

        [$sourceBatch, $fullBatch] = [$batches[0], $batches[1]];

        $sourceEnrolled = $sourceBatch->activeBatchParticipants()->count();
        $sourceBatch->update(['planned_participants' => $sourceEnrolled + 1]);

        $this->actingAs($admin)->post('/participants', [
            'name' => 'Movable Trainee',
            'designation' => 'Officer',
            'office_name' => 'Block Office',
            'department' => 'Revenue',
            'phone' => '9876543401',
            'email' => 'cap.movable@example.com',
            'batch_id' => $sourceBatch->id,
        ])->assertSessionHas('status');

        $movable = Participant::where('email', 'cap.movable@example.com')->firstOrFail();

        // Make target batch full
        $fullEnrolled = $fullBatch->activeBatchParticipants()->count();
        if ($fullEnrolled === 0) {
            $fullBatch->update(['planned_participants' => 1]);
            $this->actingAs($admin)->post('/participants', [
                'name' => 'Target Batch Occupant',
                'designation' => 'Officer',
                'office_name' => 'Block Office',
                'department' => 'Revenue',
                'phone' => '9876543402',
                'email' => 'cap.target.full@example.com',
                'batch_id' => $fullBatch->id,
            ])->assertSessionHas('status');
        } else {
            $fullBatch->update(['planned_participants' => $fullEnrolled]);
        }

        $updateResponse = $this->actingAs($admin)->put("/participants/{$movable->id}", [
            'name' => $movable->name,
            'designation' => $movable->designation,
            'office_name' => $movable->office_name,
            'department' => $movable->department,
            'phone' => $movable->phone_masked,
            'email' => $movable->email,
            'batch_id' => $fullBatch->id,
        ]);

        $updateResponse->assertSessionHasErrors('batch_id');
        $this->assertDatabaseHas('batch_participants', [
            'participant_id' => $movable->id,
            'training_batch_id' => $sourceBatch->id,
        ]);
    }
}
