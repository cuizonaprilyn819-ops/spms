<x-app-layout>
    <x-slot name="header">
        <h2 class="text-xl font-bold leading-tight text-spms-ink">{{ __('Upload MOV') }}</h2>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-4xl px-4 sm:px-6 lg:px-8">
            <div class="rounded-lg border border-gray-200 bg-white p-6 shadow-sm">
                <p class="mb-4 text-sm font-semibold text-spms-navy">{{ $questionnaire ? 'Answer the questions and attach your MOV files' : 'Choose your target and attach MOV files first' }}</p>
                @if($errors->any())<p role="alert" class="mb-4 rounded-lg bg-red-50 p-3 text-sm text-red-700">{{ $errors->first() }}</p>@endif
                <form method="POST" action="{{ route('movs.store') }}" enctype="multipart/form-data" class="space-y-6" data-action-plain>
                    @csrf
                    @if($questionnaire)
                        <input type="hidden" name="questionnaire_token" value="{{ $questionnaireToken }}">
                        <input type="hidden" name="target_ref" value="{{ $questionnaire['target_ref'] }}">
                    @else
                        <input type="hidden" name="mov_flow" value="files-first">
                        <p class="text-sm text-gray-600">AI reads your files first, prepares the title and description, and asks only about details needed for the report that are missing or unclear. You can leave this page while analysis runs.</p>
                    @endif

                    <div x-data="{
                        allocation: '', unit: '',
                        update(target, preserve = false) {
                            const choice = target.selectedOptions[0];
                            this.allocation = choice?.dataset.allocation ?? '';
                            this.unit = choice?.dataset.unit ?? '';
                            if (!preserve && this.$refs.completed) this.$refs.completed.value = choice?.dataset.completed ?? '';
                        }
                    }" x-init="update($refs.target, @js(old('completed_value') !== null))">
                        <x-input-label for="target_ref" :value="__('Select target for this MOV')" />
                        <select x-ref="target" @change="update($event.target)" @disabled($questionnaire !== null) id="target_ref" name="target_ref" required class="mt-1 block w-full rounded-lg border-gray-300">
                            <option value="">Select your target…</option>
                            <optgroup label="My accepted assigned targets">
                            @foreach($officeTargets as $target)
                                @php($assignment = $target->assignedEmployees->first()?->pivot)
                                <option value="office:{{ $target->id }}" data-allocation="{{ $assignment?->allocated_target_value }}" data-unit="{{ $target->unit_of_measure }}" data-completed="{{ $assignment?->completed_value }}" @selected(old('target_ref', $questionnaire['target_ref'] ?? (request('office_target_id') ? 'office:'.request('office_target_id') : '')) === 'office:'.$target->id)>{{ $target->title }} — {{ $target->evaluationCycle?->label }}</option>
                            @endforeach
                            </optgroup>
                            <optgroup label="Targets in my reports">
                            @foreach($targets as $target)
                                <option value="report:{{ $target->id }}" @selected(old('target_ref', $questionnaire['target_ref'] ?? (old('performance_target_id', request('performance_target_id')) ? 'report:'.old('performance_target_id', request('performance_target_id')) : '')) === 'report:'.$target->id)>{{ $target->target }} — {{ $target->targetable?->title }}</option>
                            @endforeach
                            </optgroup>
                        </select>
                        <p class="mt-2 text-xs text-gray-500">Select the target the file proves. Assigned targets appear after you accept the assignment. AI checks the file against the selected target.</p>
                        <p class="mt-2 text-sm">
                            @if($officeTargets->isEmpty() && $targets->isEmpty())No targets are available in this list.@endif
                            @if(auth()->user()->showsPersonalTargets())
                                For commitments from Planning, <a class="font-semibold underline" href="{{ route('my-targets.index') }}">open My Assigned Targets</a> to accept or upload MOV.
                            @endif
                        </p>
                        <x-input-error :messages="$errors->get('target_ref')" class="mt-2" />
                        <x-input-error :messages="$errors->get('performance_target_id')" class="mt-2" />
                        @unless($questionnaire)
                            <div x-show="allocation !== ''" class="mt-4 rounded-lg border border-gray-200 p-4">
                                <p class="mb-2 text-sm">Assigned quantity: <strong x-text="allocation + ' ' + unit"></strong></p>
                                <x-input-label for="completed_value" value="Total accomplished so far" />
                                <input x-ref="completed" id="completed_value" name="completed_value" type="number"
                                    min="0" max="9999999999.99" step="0.01" :required="allocation !== ''" :disabled="allocation === ''"
                                    value="{{ old('completed_value') }}" aria-describedby="completed-value-help" class="mt-1 block w-full rounded-lg border-gray-300">
                                <p id="completed-value-help" class="mt-2 text-xs text-gray-600">Enter the cumulative total, even if it exceeds your allocation. Include MOV that supports the entire total.</p>
                                <x-input-error :messages="$errors->get('completed_value')" class="mt-2" />
                            </div>
                        @endunless
                    </div>

                    @if($questionnaire)
                    <section class="space-y-4 rounded-lg border border-blue-200 bg-blue-50 p-4">
                        <h3 class="font-bold">AI questions for this target</h3>
                        <p class="text-sm">{{ $questionnaire['target_snapshot']['success_indicator'] }}</p>
                        <p class="text-sm">Confirmed allocation: {{ $questionnaire['target_snapshot']['quantity'] ?? 'See target indicator' }} {{ $questionnaire['target_snapshot']['unit'] }} · Due: {{ $questionnaire['target_snapshot']['deadline'] ?? 'See evaluation period' }}</p>
                        @foreach($questionnaire['questions'] as $question)
                        <div><label for="answer-{{ $question['id'] }}" class="block text-sm font-semibold">{{ $question['label'] }} {{ $question['required'] ? '*' : '(optional)' }}</label>
                            @if($question['type'] === 'text')<textarea id="answer-{{ $question['id'] }}" name="answers[{{ $question['id'] }}]" rows="3" maxlength="2000" @required($question['required']) class="mt-2 block w-full rounded-lg border-gray-300">{{ old('answers.'.$question['id']) }}</textarea>
                            @else<input id="answer-{{ $question['id'] }}" name="answers[{{ $question['id'] }}]" type="{{ $question['type'] }}" @if($question['type'] === 'number') min="0" max="9999999999.99" step="0.01" @endif @required($question['required']) value="{{ old('answers.'.$question['id']) }}" class="mt-2 block w-full rounded-lg border-gray-300">@endif
                            <x-input-error :messages="$errors->get('answers.'.$question['id'])" class="mt-1" />
                        </div>
                        @endforeach
                        <p class="text-sm"><strong>Evidence to attach:</strong> {{ $questionnaire['guidance'] }}</p>
                        <p class="text-xs text-gray-600">Your answers are reported claims. AI will check them against the actual files and identify missing or contradictory evidence.</p>
                    </section>
                    @if($progress)
                    <label class="block text-sm font-semibold">Total completed so far ({{ $questionnaire['target_snapshot']['unit'] }})<input name="completed_value" type="number" min="0" max="9999999999.99" step="0.01" required value="{{ old('completed_value', $progress->completed_value) }}" class="mt-2 block w-full rounded-lg border-gray-300"></label>
                    <p class="text-xs text-gray-600">Enter the cumulative completed quantity, not an additional amount. Your answers and MOV files should support this figure.</p>
                    @endif
                    <div>
                        <x-input-label for="title" :value="__('MOV Title (automatically prepared)')" />
                        <x-text-input id="title" name="title" type="text" class="mt-1 block w-full" :value="old('title', $questionnaire['mov_title'] ?? \Illuminate\Support\Str::limit('Evidence for: '.$questionnaire['target_snapshot']['title'], 255, ''))" />
                        <p class="mt-2 text-xs text-gray-500">Prepared from your selected target. You can edit it or leave it as provided. AI summarizes your answers and files after upload.</p>
                        <x-input-error :messages="$errors->get('title')" class="mt-2" />
                    </div>

                    <div>
                        <x-input-label for="description" :value="__('Description (automatically prepared)')" />
                        <textarea id="description" name="description" rows="3" class="mt-1 block w-full rounded-lg border-gray-300 shadow-sm focus:border-spms-sky focus:ring-spms-sky">{{ old('description', $questionnaire['mov_description'] ?? \Illuminate\Support\Str::limit('Supporting files for: '.$questionnaire['target_snapshot']['success_indicator'], 2000, '')) }}</textarea>
                        <x-input-error :messages="$errors->get('description')" class="mt-2" />
                    </div>

                    @endif
                    <div x-data="{
                        enabled: typeof DataTransfer === 'function',
                        selectedFiles: [],
                        notice: '',
                        validateFiles(files) {
                            if (files.length > {{ \App\Support\MovUpload::MAX_FILES }}) return 'Select at most 20 files.';
                            if (files.some(file => !/\.(jpe?g|png|webp)$/i.test(file.name))) return 'Select JPEG, PNG, or WebP images only.';
                            if (files.some(file => file.size > 10 * 1024 * 1024)) return 'Each file must be 10 MB or smaller.';
                            if (files.reduce((sum, file) => sum + file.size, 0) > {{ \App\Support\MovUpload::MAX_TOTAL_BYTES }}) return 'Select up to 35 MB per batch.';
                            return '';
                        },
                        setFiles(files) {
                            const selection = new DataTransfer();
                            files.forEach(file => selection.items.add(file));
                            this.$refs.files.files = selection.files;
                            this.selectedFiles = files;
                        },
                        addFiles(picker) {
                            const files = [...this.selectedFiles, ...picker.files];
                            picker.value = '';
                            this.notice = this.validateFiles(files);
                            if (!this.notice) this.setFiles(files);
                        },
                        removeFile(index) {
                            this.setFiles(this.selectedFiles.filter((_, position) => position !== index));
                            this.notice = '';
                            this.$refs.addFiles.focus();
                        }
                    }">
                        <x-input-label for="files" :value="__('MOV Files')" />
                        <input id="files" x-ref="files" name="files[]" type="file" multiple required
                            accept="{{ \App\Support\MovUpload::IMAGE_ACCEPT }}" aria-describedby="mov-file-limits"
                            :class="{ 'sr-only': enabled }"
                            @change="if (!enabled) { $el.setCustomValidity(validateFiles(Array.from($el.files))); $el.reportValidity(); }"
                            @invalid="if (enabled) { $event.preventDefault(); notice = 'Select at least one MOV file.'; $refs.addFiles.focus(); }"
                            class="mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-700 shadow-sm file:mr-4 file:rounded-lg file:border-0 file:bg-spms-navy file:px-4 file:py-2 file:text-sm file:font-semibold file:text-white focus:border-spms-sky focus:outline-none focus:ring-spms-sky">
                        <div x-cloak x-show="enabled" class="mt-1 space-y-2 rounded-lg border border-gray-300 p-3">
                            <input x-ref="picker" type="file" class="hidden" multiple
                                accept="{{ \App\Support\MovUpload::IMAGE_ACCEPT }}" @change="addFiles($el)">
                            <div class="flex flex-wrap items-center gap-3">
                                <button x-ref="addFiles" type="button" @click="$refs.picker.click()" aria-describedby="mov-file-limits"
                                    class="inline-flex min-h-11 items-center gap-2 rounded-lg bg-spms-navy px-4 py-2 text-sm font-semibold text-white hover:bg-spms-navy-hover focus:outline-none focus:ring-2 focus:ring-spms-sky">
                                    <span aria-hidden="true" class="text-lg leading-none">+</span> Add files
                                </button>
                                <span class="text-sm text-gray-600" aria-live="polite" x-text="selectedFiles.length ? selectedFiles.length + (selectedFiles.length === 1 ? ' file selected' : ' files selected') : 'No files selected'"></span>
                            </div>
                            <ul x-show="selectedFiles.length" class="divide-y divide-gray-200">
                                <template x-for="(file, index) in selectedFiles" :key="index">
                                    <li class="flex items-center justify-between gap-3 py-2">
                                        <span class="min-w-0 break-words text-sm text-spms-ink" x-text="file.name"></span>
                                        <button type="button" @click="removeFile(index)" :aria-label="'Remove ' + file.name"
                                            class="inline-flex min-h-11 shrink-0 items-center gap-2 rounded-lg border border-red-200 px-3 py-2 text-sm font-semibold text-spms-red hover:bg-red-50 focus:outline-none focus:ring-2 focus:ring-spms-sky">
                                            <span aria-hidden="true" class="text-lg leading-none">×</span> Remove
                                        </button>
                                    </li>
                                </template>
                            </ul>
                            <p x-show="notice" x-text="notice" role="alert" class="text-sm text-red-700"></p>
                        </div>
                        <p id="mov-file-limits" class="mt-2 text-xs text-gray-500">JPEG, PNG, and WebP images only. Up to 20 images per submission, 10 MB per image and 35 MB total.</p>
                        <x-input-error :messages="$errors->get('files')" class="mt-2" />
                        @foreach($errors->get('files.*') as $messages)<x-input-error :messages="$messages" class="mt-2" />@endforeach
                        <x-input-error :messages="$errors->get('file')" class="mt-2" />
                    </div>

                    <div class="flex flex-wrap items-center justify-end gap-3">
                        <a href="{{ route('movs.index') }}" class="rounded-lg border border-gray-300 px-5 py-3 text-sm font-semibold text-spms-ink transition hover:bg-gray-50">Cancel</a>
                        <x-primary-button>{{ $questionnaire ? 'Upload files and analyze answers' : 'Upload MOV and analyze files' }}</x-primary-button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-app-layout>
