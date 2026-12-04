        <!-- Section 3: Trainer Deployment -->
        <div class="space-y-4">
            <h2 class="text-sm font-bold text-slate-900 uppercase tracking-wider pb-2 border-b border-slate-200">
                3. Trainer Deployment
            </h2>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label for="primary_trainer_id" class="block text-xs font-semibold text-slate-700 mb-1">
                        Primary Master Trainer <span class="text-rose-500">*</span>
                    </label>
                    <select id="primary_trainer_id" name="primary_trainer_id" required
                        class="w-full rounded-xl border border-slate-300 px-3.5 py-2.5 text-xs text-slate-900 focus:border-blue-500 focus:outline-none">
                        <option value="">-- Assign Primary Trainer --</option>
                        @foreach($trainers as $trainer)
                            <option value="{{ $trainer->id }}" {{ (string) old('primary_trainer_id', $selectedPrimaryTrainerId ?? null) === (string) $trainer->id ? 'selected' : '' }}>
                                {{ $trainer->name }} ({{ $trainer->email }})
                            </option>
                        @endforeach
                    </select>
                    @error('primary_trainer_id')
                        <p class="text-[11px] font-semibold text-rose-600 mt-1">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="co_trainer_id" class="block text-xs font-semibold text-slate-700 mb-1">
                        Co-Trainer <span class="text-slate-400 font-normal">(Optional)</span>
                    </label>
                    <select id="co_trainer_id" name="co_trainer_id"
                        class="w-full rounded-xl border border-slate-300 px-3.5 py-2.5 text-xs text-slate-900 focus:border-blue-500 focus:outline-none">
                        <option value="">-- None / Single Trainer --</option>
                        @foreach($trainers as $trainer)
                            <option value="{{ $trainer->id }}" {{ (string) old('co_trainer_id', $selectedCoTrainerId ?? null) === (string) $trainer->id ? 'selected' : '' }}>
                                {{ $trainer->name }}
                            </option>
                        @endforeach
                    </select>
                    @error('co_trainer_id')
                        <p class="text-[11px] font-semibold text-rose-600 mt-1">{{ $message }}</p>
                    @enderror
                </div>
            </div>

            <p id="trainer_empty_hint" class="text-[11px] font-medium text-amber-700 {{ $trainers->isEmpty() ? '' : 'hidden' }}">
                No active field trainers found for the selected district. Please assign or register a field trainer for this district first.
            </p>
        </div>
