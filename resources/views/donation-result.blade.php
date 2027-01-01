@extends('layout')

@section('title', 'La tua donazione')

@php
    $amount = number_format($donation->amount / 100, 2, ',', '.').' €';
    $plan = $donation->recurringPlan;
@endphp

@section('content')
@switch($donation->status)
    @case(App\Enums\DonationStatus::Paid)
        <h1>Grazie!</h1>
        <p>La tua donazione di {{ $amount }} per {{ $donation->campaign->name }} è andata a buon fine.</p>
        @if ($plan)
            <p>Si ripeterà {{ $plan->frequency === App\Enums\Frequency::Year ? 'ogni anno' : 'ogni mese' }}.@if ($plan->next_charge_on) Il prossimo addebito è previsto il {{ $plan->next_charge_on->format('d/m/Y') }}.@endif</p>
            @if (config('branding.email'))<p>Per modificarla o interromperla scrivi a <a href="mailto:{{ config('branding.email') }}">{{ config('branding.email') }}</a>.</p>@endif
        @endif
        @break
    @case(App\Enums\DonationStatus::Failed)
        <h1>Pagamento non riuscito</h1>
        <p>Non risulta nessuna donazione. Puoi riprovare quando vuoi, anche con un altro metodo.</p>
        @if ($donation->campaign->active)<p><a class="button" href="{{ route('donate', $donation->campaign) }}">Riprova</a></p>@endif
        @break
    @case(App\Enums\DonationStatus::Refunded)
        <h1>Donazione rimborsata</h1>
        <p>L'importo ti è stato restituito.</p>
        @break
    @default
        <h1>Pagamento in verifica</h1>
        <p>Stiamo aspettando la conferma del pagamento. Di solito bastano pochi secondi: non ripetere la donazione.</p>
        <p><a class="button" href="{{ route('donations.return', $donation) }}">Controlla di nuovo</a></p>
@endswitch
@endsection
