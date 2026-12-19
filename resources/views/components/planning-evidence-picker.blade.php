@props(['maxFiles' => 20])
<div x-data="planningEvidencePicker({ maxFiles: @js($maxFiles) })" class="space-y-3" data-planning-evidence-picker>
    <label class="block text-sm font-semibold">MOV files (JPEG, PNG, or WebP)
        <input x-ref="input" type="file" name="files[]" multiple required accept="{{ \App\Support\MovUpload::IMAGE_ACCEPT }}" @change="choose($event)" class="mt-2 block w-full text-sm">
    </label>
    <p class="text-xs text-slate-600">Select several files together, or click Add more files to keep adding to your selection. Up to {{ $maxFiles }} {{ Str::plural('file', $maxFiles) }} available; 10 MB per image and 32 MB total per accomplishment.</p>
    <button type="button" class="is-secondary" x-show="files.length" x-cloak @click="$refs.input.click()">Add more files</button>
    <p class="text-sm font-medium" role="status" x-show="files.length" x-cloak x-text="files.length + ' file(s) selected'"></p>
    <ul class="space-y-2 text-sm" aria-label="Selected MOV files">
        <template x-for="(file, index) in files" :key="index">
            <li class="flex items-center justify-between gap-3 rounded border border-slate-200 p-2"><span class="break-all" x-text="file.name"></span><button type="button" class="is-secondary" @click="remove(index)" :aria-label="'Remove ' + file.name">Remove</button></li>
        </template>
    </ul>
    <p class="text-sm text-red-700" role="alert" x-show="error" x-cloak x-text="error"></p>
</div>
