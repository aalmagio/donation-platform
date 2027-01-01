/**
 * Invia i dati della carta dal browser del donatore direttamente al gateway.
 *
 * I dati della carta non devono mai arrivare al server della piattaforma: non dare
 * un attributo "name" ai campi della carta, così un invio normale del modulo non li include.
 *
 *   const { data } = await creaDonazione();            // POST /api/v1/campaigns/{campagna}/donations
 *   await DonationCard.pay(data.payment.card_form, {
 *     number: '…', month: '05', year: '27', cvv: '…', holder: 'Ada Rossi',
 *   });
 *
 * Se va tutto bene il donatore lascia la pagina: passa dalla banca, se serve, e poi dal
 * ritorno della donazione. Se il gateway rifiuta i dati solleva un errore e si può correggere.
 */
window.DonationCard = {
  async pay(form, card) {
    const gateways = {
      fabrick: () => this._fabrick(form, card),
    };

    if (!form || !gateways[form.gateway]) {
      throw new Error('Questo pagamento non accetta la carta nel modulo.');
    }

    const url = new URL((await gateways[form.gateway]()) || form.return_url);
    if (!['https:', 'http:'].includes(url.protocol)) {
      throw new Error('Indirizzo di ritorno non valido.');
    }
    window.location.assign(url.href);
  },

  /** @see https://docs.fabrick.com/payment-hub-and-orchestra/ecommerce/integration-methods/api-only/ */
  async _fabrick(form, card) {
    const response = await fetch(form.submit_url, {
      method: 'POST',
      credentials: 'omit',
      headers: { 'Content-Type': 'application/json', PaymentToken: form.payment_token },
      body: JSON.stringify({
        shopLogin: form.shop_login,
        buyer: { name: card.holder },
        paymentType: 'CREDITCARD',
        paymentTypeDetails: {
          creditcard: {
            number: card.number.replace(/\D/g, ''),
            expMonth: String(card.month).padStart(2, '0'),
            expYear: String(card.year).slice(-2),
            CVV: card.cvv,
          },
        },
      }),
    });
    const { error, payload } = await response.json();

    if (error?.code !== '0') {
      throw Object.assign(new Error(error?.description || 'Carta non accettata.'), { code: error?.code });
    }

    return payload?.userRedirect?.href;
  },
};
