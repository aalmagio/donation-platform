<!doctype html>
<html lang="it">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Pagamento di prova</title>
<style>body{font:1rem/1.5 system-ui,sans-serif;max-width:32rem;margin:4rem auto;padding:0 1rem}button{font:inherit;padding:.5rem 1rem;margin-right:.5rem}</style></head>
<body>
<h1>Pagamento di prova</h1>
<p>Questo gateway è finto: non viene addebitato nulla.</p>
<p>Importo: <strong>{{ number_format($state['amount'] / 100, 2, ',', '.') }} {{ $state['currency'] }}</strong></p>
<form method="post" action="{{ route('fake-gateway.update', $reference) }}">
    @csrf
    <button name="outcome" value="paid">Paga</button>
    <button name="outcome" value="failed">Rifiuta</button>
</form>
</body>
</html>
