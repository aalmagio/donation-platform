<?php

namespace App\Contracts;

use App\Data\PaymentResult;
use App\Data\PaymentStart;
use App\Models\Payment;
use Illuminate\Http\Request;

/**
 * Contratto che ogni gateway di pagamento deve rispettare.
 *
 * I dati della carta non passano mai da qui: il donatore li inserisce
 * sulla pagina del gateway, oppure il suo browser li invia al gateway.
 */
interface PaymentGateway
{
    /**
     * Apre il pagamento presso il gateway e dice come far pagare il donatore:
     * su una pagina del gateway o con la carta scritta nel modulo.
     * Solleva un'eccezione se il gateway non risponde o rifiuta la richiesta.
     */
    public function start(Payment $payment, string $returnUrl, string $notificationUrl): PaymentStart;

    /**
     * Chiede al gateway lo stato reale del pagamento.
     * È l'unica fonte di verità: né il ritorno del donatore né la notifica
     * bastano da soli per considerare pagata una donazione.
     * Solleva un'eccezione se il gateway non risponde.
     */
    public function result(Payment $payment): PaymentResult;

    /**
     * Estrae da una notifica il riferimento del pagamento (Payment::$reference).
     * Restituisce null se la notifica non riguarda un pagamento.
     */
    public function referenceFromNotification(Request $request): ?string;
}
