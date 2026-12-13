@props(['period', 'heading' => 'Review target'])
<x-app-layout>
    <x-slot name="header">
        <h1 class="text-2xl font-bold">{{ $heading }}</h1>
        <p class="mt-1 text-sm text-slate-600">{{ $period->label }}</p>
    </x-slot>
    {{ $slot }}
</x-app-layout>
