            <form method="POST" action="{{ route('target-documents.store') }}" enctype="multipart/form-data" class="mt-6 space-y-4"
                x-data="{ busy: false, period: @js((string) old('evaluation_cycle_id', $defaultCycleId)), roots: @js($sharedRoots), get options() { return this.roots[this.period] || [] } }" @submit="busy = true">
                @csrf
                <div><label for="document-cycle" class="block text-sm font-semibold">Evaluation period</label>
                    <select id="document-cycle" name="evaluation_cycle_id" x-model="period" required class="mt-1 w-full rounded-lg border-gray-300">
                        <option value="">Select an open period</option>
                        @foreach($cycles as $cycle)<option value="{{ $cycle->id }}" @selected(old('evaluation_cycle_id', $defaultCycleId) == $cycle->id)>{{ $cycle->label }}</option>@endforeach
                    </select>
                </div>
                <div x-show="options.length" x-cloak>
                    <label class="text-sm font-semibold" x-show="options.length > 1">Campus OPCR
                        <select name="workspace_office_id" :required="options.length > 1" :disabled="options.length < 2" class="mt-1 w-full rounded-lg border-gray-300">
                            <option value="">Select the campus</option>
                            <template x-for="office in options" :key="office.id"><option :value="office.id" x-text="office.name"></option></template>
                        </select>
                    </label>
                    <p class="text-sm" x-show="options.length === 1">Shared campus OPCR · <strong x-text="options[0]?.name"></strong></p>
                </div>
                <p x-show="period && !options.length" x-cloak class="text-sm">This upload stays in your private documents.</p>
                @error('workspace_office_id')<p role="alert">{{ $message }}</p>@enderror
                @if($cycles->isEmpty())<p class="text-sm text-amber-800">Ask the administrator to open an evaluation period before uploading.</p>@endif
                <div><label for="main-campus-file" class="block text-sm font-semibold">Target planning file</label><input id="main-campus-file" name="file" type="file" accept=".pdf,.doc,.docx,.xls,.xlsx" required class="mt-2 block w-full rounded-lg border border-gray-300 p-3 text-sm"/></div>
                <p class="text-xs text-gray-500">PDF, Word (.doc/.docx), or Excel (.xls/.xlsx), up to {{ round(\App\Models\TargetDocument::uploadLimitBytes() / 1024 / 1024, 2) }} MB. OpenAI receives planning pages and the applicable office and personnel catalogue. Short PDFs and files that cannot be processed locally may be sent in full. Word and Excel files are sent as uploaded. Split Excel sheets larger than 1,000 rows before uploading.</p>
                <button type="submit" :disabled="busy" @disabled($cycles->isEmpty()) class="rounded-lg bg-spms-navy px-5 py-3 text-sm font-semibold text-white disabled:opacity-50" x-text="busy ? 'Uploading…' : 'Upload document'">Upload document</button>
            </form>
