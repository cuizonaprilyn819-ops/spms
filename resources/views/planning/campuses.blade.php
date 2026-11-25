<x-app-layout><x-slot name="header"><h1 class="text-2xl font-bold">Campuses and planning access</h1><p class="text-sm text-slate-600">Configure campus reporting paths and choose the starting OPCR level for a new period.</p></x-slot>
<div class="planning-page mx-auto max-w-6xl space-y-6 p-6">@include('planning.messages')
<p class="spms-alert" data-tone="info">Campus OPCR → DPCR → UPCR → IPCR, or individual proposals → UPCR review → DPCR review → Campus OPCR. University-based periods can include a University OPCR above the campus. Existing records keep their reporting paths.</p>
<section class="planning-card"><h2>Campus catalogue</h2><div class="flex flex-wrap gap-2">@foreach($campuses as $campus)<span class="spms-badge" data-tone="info">{{ $campus->name }} · {{ $campus->code }}</span>@endforeach</div>
<form class="planning-form" method="post" action="{{ route('planning.campus-store') }}">@csrf<div class="grid gap-3 sm:grid-cols-3"><label>Campus name<input name="name" required maxlength="255"></label><label>Code<input name="code" required maxlength="50"></label><label>Imported campus reference (optional)<input name="legacy_reference" type="number" min="0"></label></div><button>Add campus</button></form></section>
<details class="planning-card"><summary>Create a university or campus office</summary><form class="planning-form" method="post" action="{{ route('planning.campus-office') }}">@csrf<label>Office name<input name="name" required></label><label>Code<input name="code" required></label>@include('planning.campus-choice')<button>Create office</button></form></details>
<details class="planning-card" x-data="{
    search: '',
    matches(office) {
        return office.dataset.officeSearch.toLowerCase().includes(this.search.trim().toLowerCase());
    },
    get hasMatches() {
        return Array.from(this.$refs.officeList.children).some(office => this.matches(office));
    }
}">
    <summary>Classify existing offices</summary>
    <p class="text-sm text-slate-600">Imported identifiers remain unchanged. Branches with existing commitments cannot be reclassified.</p>
    <div class="planning-form" x-cloak>
        <label for="classify-office-search">Search offices</label>
        <input id="classify-office-search" type="search" x-model="search" placeholder="Search by office name or code" aria-controls="classify-office-results">
    </div>
    <p class="mt-4 text-sm text-slate-600" role="status" x-show="search.trim() && !hasMatches" x-cloak>No offices match your search.</p>
    <div id="classify-office-results" x-ref="officeList">
        @foreach($offices as $office)
            <form class="planning-form border-b pb-4" method="post" action="{{ route('planning.campus-classify', $office) }}"
                data-office-search="{{ $office->name }} {{ $office->code }}" x-show="matches($el)">
                @csrf
                <h3>{{ $office->name }} <span class="spms-badge">{{ $office->organization_scope }}</span></h3>
                @include('planning.campus-choice', ['selectedOffice' => $office])
                <button>Save classification</button>
            </form>
        @endforeach
    </div>
</details>
<section class="planning-card"><h2>Planning Officer assignments</h2><p class="text-sm text-slate-600">Access grants supplement the existing Planning Officer role. Central grants cover the university; campus grants cover the selected campus.</p>
@foreach($grants as $grant)<div class="flex flex-wrap items-center justify-between gap-3 border-b py-3"><p>{{ $grant->user->name }} · <span class="spms-badge" data-tone="primary">{{ $grant->campus?->name ?? 'Central university' }}</span></p><form method="post" action="{{ route('planning.grant-revoke',$grant) }}">@csrf @method('DELETE')<button class="spms-button spms-button-danger">Revoke scope</button></form></div>@endforeach
<form class="planning-form" method="post" action="{{ route('planning.grant') }}">@csrf<label>Planning Officer<select name="user_id" required>@foreach($people->filter(fn($p)=>$p->hasRole('Planning Officer')) as $person)<option value="{{ $person->id }}">{{ $person->name }}</option>@endforeach</select></label><label>Access scope<select name="scope"><option value="campus">Selected campus</option><option value="central">Central university</option></select></label><label>Campus (leave blank for central)<select name="campus_id"><option value="">Central university</option>@foreach($campuses as $campus)<option value="{{ $campus->id }}">{{ $campus->name }}</option>@endforeach</select></label><label>Assignment basis<textarea name="reason" required maxlength="1000"></textarea></label><button>Save planning scope</button></form></section>
<details class="planning-card"><summary>Activate campus or university planning for a new period</summary><p class="spms-alert" data-tone="warning">Verify every participating office, reviewer, duty and allocation input. Activation does not move old reports or enable AI, email or reminders. Both downward cascading and upward proposals are available.</p>
@forelse($cycles->where('planning_enabled',false) as $cycle)<form class="planning-form border-b pb-4" method="post" action="{{ route('planning.campus-activate',$cycle) }}">@csrf<h3>{{ $cycle->label }}</h3>
<label>Starting OPCR level<select name="planning_root_level" required><option value="campus">Campus OPCR → DPCR → UPCR → IPCR</option><option value="university">University OPCR → Campus OPCR → DPCR → UPCR → IPCR</option></select></label>
<p class="text-sm text-slate-600">Campus-based planning needs verified campus branches and campus Planning Officer assignments. It does not require a University OPCR or a central planning grant.</p>
<label>University root office (required only for university-based planning)<select name="university_office_id"><option value="">No university root — campus-based planning</option>@foreach($offices->where('organization_scope','university') as $office)<option value="{{ $office->id }}">{{ $office->name }}</option>@endforeach</select></label><label>Readiness record<textarea name="planning_readiness" required minlength="20" maxlength="5000"></textarea></label><label class="spms-choice"><input name="confirmed" value="1" type="checkbox" required> I verified reporting paths, duties, reviewer assignments and allocation inputs.</label><button>Activate planning for this period</button></form>@empty<p>No new open periods are available.</p>@endforelse</details>
<a class="text-blue-700 underline" href="{{ route('planning.index') }}">Return to Commitment Planning</a>
</div></x-app-layout>
