@extends('layouts.app')
@section('title','Add lead')
@section('heading','Add lead')
@section('content')
<div class="max-w-3xl bg-white border rounded-xl p-6">
    <h1 class="text-2xl font-bold mb-2">Create lead</h1>
    <p class="text-sm text-slate-500 mb-5">New leads start with the status New Lead. Update their status as they progress.</p>
    <form method="post" action="{{ route('leads.store') }}" class="grid md:grid-cols-2 gap-4">
        @csrf
        @foreach(['name'=>'Full name','email'=>'Email','phone'=>'Phone','location_city'=>'City','location_state'=>'State'] as $key=>$label)
            <label class="text-sm">{{ $label }}<input name="{{ $key }}" value="{{ old($key) }}" class="mt-1 w-full border rounded-lg p-3" {{ $key==='name'?'required':'' }}></label>
        @endforeach
        <label class="text-sm">Source
            <select name="source" class="mt-1 w-full border rounded-lg p-3">
                @foreach(['manual','meta_lead','pixel','inbound','form'] as $source)
                    <option value="{{ $source }}">{{ ucfirst(str_replace('_',' ',$source)) }}</option>
                @endforeach
            </select>
        </label>
        <label class="text-sm">Initial lead status
            <input value="New Lead" readonly class="mt-1 w-full border rounded-lg p-3 bg-slate-50">
        </label>
        <label class="text-sm">Score<input type="number" name="score" min="0" max="100" value="0" class="mt-1 w-full border rounded-lg p-3"></label>
        <div class="md:col-span-2">
            <button class="bg-blue-700 text-white rounded-lg px-5 py-3">Save lead</button>
            <a href="{{ route('leads.index') }}" class="ml-3 text-slate-500">Cancel</a>
        </div>
    </form>
</div>
@endsection
