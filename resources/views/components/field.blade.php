@props(['name', 'label', 'type' => 'text'])
<div class="field">
    <label for="{{ $name }}">{{ $label }}</label>
    <input id="{{ $name }}" type="{{ $type }}" data-donor="{{ $name }}" aria-describedby="{{ $name }}-error" {{ $attributes }}>
    <p class="error" id="{{ $name }}-error"></p>
</div>
