@extends('layouts.app')
@section('title', $rubrique['libelle'])
@section('content')
<div class="space-y-4">
    <div class="flex items-center gap-3">
        <span class="text-4xl" aria-hidden="true">{{ $rubrique['icone'] }}</span>
        <div>
            <h2 class="text-2xl font-bold text-gray-800">{{ $rubrique['libelle'] }}</h2>
            <p class="text-sm text-gray-500">{{ $rubrique['description'] }}</p>
        </div>
    </div>
    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        @foreach($rubrique['liens'] as $l)
        <a href="{{ $l->url }}" class="bg-white border border-gray-200 border-l-4 border-l-blue-600 rounded-xl p-4 shadow-sm hover:shadow-md transition">
            <span class="block font-semibold text-gray-900">{{ $l->libelle }}</span>
            <span class="block text-sm text-gray-500 mt-0.5">{{ $l->description }}</span>
        </a>
        @endforeach
    </div>
</div>
@endsection
