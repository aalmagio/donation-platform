<!doctype html>
<html lang="it">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>La tua donazione</title>
<style>body{font:1rem/1.5 system-ui,sans-serif;max-width:32rem;margin:4rem auto;padding:0 1rem}button{font:inherit;padding:.5rem 1rem;margin-right:.5rem}</style></head>
<body>
@switch($donation->status)
    @case(App\Enums\DonationStatus::Paid)
        <h1>Grazie!</h1>
        <p>La tua donazione è andata a buon fine.</p>
        @break
    @case(App\Enums\DonationStatus::Failed)
        <h1>Pagamento non riuscito</h1>
        <p>Non risulta nessuna donazione. Puoi riprovare quando vuoi.</p>
        @break
    @case(App\Enums\DonationStatus::Refunded)
        <h1>Donazione rimborsata</h1>
        <p>L'importo ti è stato restituito.</p>
        @break
    @default
        <h1>Pagamento in verifica</h1>
        <p>Stiamo aspettando la conferma del pagamento.</p>
@endswitch
</body>
</html>
