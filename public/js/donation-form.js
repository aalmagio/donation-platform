/** Modulo della pagina di donazione. Usa le API pubbliche descritte in docs/openapi.yaml. */
(() => {
  const form = document.getElementById('donation');
  if (!form) return;

  const $ = (selector) => form.querySelector(selector);
  const $$ = (selector) => [...form.querySelectorAll(selector)];
  const byId = (id) => document.getElementById(id);
  const checked = (name) => $(`input[name="${name}"]:checked`)?.value;
  const button = $('button[type="submit"]');
  const euro = (cents) => new Intl.NumberFormat('it-IT', { style: 'currency', currency: 'EUR' }).format(cents / 100);
  const amounts = () => $(`.amounts[data-frequency="${checked('frequency')}"]`);

  /** Centesimi, oppure null se l'importo scritto non è valido. */
  const amount = () => {
    const choice = amounts().querySelector('input:checked')?.value;
    if (choice !== 'other') return Number(choice);
    // "1.000" in italiano è mille: il punto vale come separatore decimale solo davanti a una o due cifre finali.
    const text = byId('amount').value.replace(/[\s€]/g, '');
    const match = /^(\d{1,3}(?:\.\d{3})+|\d+)(?:[.,](\d{1,2}))?$/.exec(text);
    return match ? Number(match[1].replace(/\./g, '')) * 100 + Number((match[2] || '').padEnd(2, '0')) : null;
  };

  const usesCard = () => checked('method') === 'card' && byId('card');

  const refresh = () => {
    const frequency = checked('frequency');
    const recurring = frequency !== 'once';
    const company = checked('type') === 'company';

    $$('.amounts').forEach((group) => { group.hidden = group.dataset.frequency !== frequency; });
    byId('other-amount').hidden = amounts().querySelector('input:checked')?.value !== 'other';
    $('.person').hidden = company;
    $('.company').hidden = !company;

    const methods = $$('input[name="method"]');
    methods.forEach((input) => { input.disabled = recurring && input.dataset.recurring !== '1'; });
    if ($('input[name="method"]:checked')?.disabled) {
      const other = methods.find((input) => !input.disabled);
      $('input[name="method"]:checked').checked = false;
      if (other) other.checked = true;
    }
    if (byId('card')) byId('card').hidden = !usesCard();

    const cents = amount();
    const every = frequency === 'year' ? 'ogni anno' : 'ogni mese';
    const { organization, email } = form.dataset;
    byId('recurring-notice').hidden = !recurring;
    byId('recurring-notice').textContent = `Donando autorizzi ${organization} ad addebitare ${cents ? euro(cents) : "l'importo scelto"} ${every} `
      + 'sul metodo di pagamento che usi ora. I suoi dati li conserva il gestore del pagamento, non noi. '
      + (email ? `Puoi interrompere la donazione quando vuoi scrivendo a ${email}.` : 'Puoi interrompere la donazione quando vuoi.');
    button.textContent = cents ? `Dona ${euro(cents)}${recurring ? ` ${every}` : ''}` : 'Dona';
  };

  const errors = [];
  const fail = (input, message) => {
    input.setAttribute('aria-invalid', 'true');
    input.closest('.field').querySelector('.error').textContent = message;
    errors.push(input);
  };
  const clear = () => {
    errors.length = 0;
    $$('[aria-invalid]').forEach((element) => element.removeAttribute('aria-invalid'));
    $$('.error').forEach((element) => { element.textContent = ''; });
    byId('form-error').hidden = true;
  };
  const alertUser = (message) => {
    byId('form-error').textContent = message;
    byId('form-error').hidden = false;
  };
  const focusFirst = () => {
    const first = errors[0];
    if (!first) return;
    const details = first.closest('details');
    if (details) details.open = true;
    first.focus();
  };

  const card = () => {
    const [, month, year] = /^(\d{1,2})\s*\/?\s*(?:20)?(\d{2})$/.exec(byId('card-expiry').value.trim()) || [];
    return {
      holder: byId('card-holder').value.trim(),
      number: byId('card-number').value.replace(/\D/g, ''),
      cvv: byId('card-cvv').value.trim(),
      month,
      year,
    };
  };

  const validate = () => {
    const min = Number(amounts().dataset.min);
    const cents = amount();
    if (cents === null) fail(byId('amount'), 'Scrivi un importo, per esempio 25 oppure 25,50.');
    else if (cents < min) fail(byId('amount'), `L'importo minimo è ${euro(min)}.`);

    $$('[data-donor]').filter((input) => !input.closest('[hidden]')).forEach((input) => {
      if (input.required && !input.value.trim()) fail(input, 'Questo dato è necessario.');
      else if (!input.checkValidity()) fail(input, 'Controlla questo dato.');
    });

    if (!checked('method')) {
      byId('method-error').textContent = 'Nessun metodo di pagamento accetta questo tipo di donazione.';
      errors.push($('input[name="frequency"]'));
    }

    if (usesCard()) {
      const { holder, number, cvv, month, year } = card();
      if (!holder) fail(byId('card-holder'), 'Questo dato è necessario.');
      if (!/^\d{12,19}$/.test(number)) fail(byId('card-number'), 'Controlla il numero della carta.');
      if (!month || month < 1 || month > 12 || new Date(2000 + Number(year), Number(month), 1) <= new Date()) {
        fail(byId('card-expiry'), 'Controlla la scadenza, per esempio 05/29.');
      }
      if (!/^\d{3,4}$/.test(cvv)) fail(byId('card-cvv'), 'Sono 3 o 4 cifre.');
    }

    $$('input[name="consent"]').filter((input) => input.required && !input.checked).forEach((input) => {
      input.setAttribute('aria-invalid', 'true');
      byId('consent-error').textContent = 'Per donare serve il consenso obbligatorio qui sopra.';
      errors.push(input);
    });

    return errors.length === 0;
  };

  const payload = () => {
    const donor = { type: checked('type') };
    $$('[data-donor]').filter((input) => !input.closest('[hidden]') && input.value.trim())
      .forEach((input) => { donor[input.dataset.donor] = input.value.trim(); });

    return {
      amount: amount(),
      frequency: checked('frequency'),
      method: checked('method'),
      donor,
      consents: Object.fromEntries($$('input[name="consent"]').map((input) => [input.value, input.checked])),
    };
  };

  // Stessi dati, stessa chiave: se la risposta si perde o la carta viene rifiutata non nasce un doppione.
  let last = { body: null, key: null };
  const keyFor = (body) => {
    if (body !== last.body) {
      last = { body, key: [...crypto.getRandomValues(new Uint8Array(16))].map((b) => b.toString(16).padStart(2, '0')).join('') };
    }
    return last.key;
  };

  const create = async () => {
    const body = JSON.stringify(payload());
    const response = await fetch(form.dataset.endpoint, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'Idempotency-Key': keyFor(body) },
      body,
    });
    const json = await response.json().catch(() => ({}));

    if (response.status === 422 && json.errors) {
      Object.keys(json.errors).forEach((name) => {
        const input = name === 'amount' ? byId('amount') : $(`[data-donor="${name.replace('donor.', '')}"]`);
        if (input) fail(input, name === 'donor.tax_code' ? 'Il codice fiscale non è corretto.' : 'Controlla questo dato.');
      });
      // L'importo può venire da un pulsante: in quel caso il campo è nascosto.
      if (json.errors.amount && byId('other-amount').hidden) alertUser('Questo importo non è accettato.');
      else alertUser('Alcuni dati non vanno bene: controlla i campi segnalati.');
      focusFirst();
      return null;
    }
    if (!response.ok) {
      // La donazione non è partita: il prossimo tentativo deve crearne una nuova.
      last = { body: null, key: null };
      alertUser(response.status === 429
        ? 'Troppi tentativi ravvicinati. Aspetta un minuto e riprova.'
        : 'Il servizio di pagamento non risponde. Non è stato addebitato nulla: riprova tra poco.');
      return null;
    }

    return json.data;
  };

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    clear();
    if (!validate()) return focusFirst();

    button.disabled = true;
    button.textContent = 'Un attimo…';
    let leaving = false;

    try {
      const donation = await create();
      if (donation?.payment.card_form) {
        try {
          await window.DonationCard.pay(donation.payment.card_form, card());
          leaving = true;
        } catch (error) {
          // Senza codice non sappiamo se il gateway ha ricevuto la richiesta.
          alertUser(error.code
            ? 'La carta non è stata accettata. Controlla i dati oppure usa un altro metodo.'
            : 'Non siamo riusciti a contattare il gestore del pagamento. Controlla la connessione e riprova.');
        }
      } else if (donation?.payment.redirect_url) {
        leaving = true;
        window.location.assign(donation.payment.redirect_url);
      } else if (donation) {
        last = { body: null, key: null };
        alertUser('Questo pagamento è già concluso. Per donare ancora premi di nuovo il pulsante.');
      }
    } catch {
      alertUser('Connessione assente o instabile. Controlla la rete e riprova: la donazione non verrà creata due volte.');
    }

    if (!leaving) {
      button.disabled = false;
      refresh();
    }
  });

  // Chi torna indietro dal gateway ritrova il pulsante attivo.
  window.addEventListener('pageshow', () => { button.disabled = false; refresh(); });
  form.addEventListener('change', refresh);
  byId('amount').addEventListener('input', refresh);
  byId('card-number')?.addEventListener('input', ({ target }) => {
    if (target.selectionStart !== target.value.length) return;
    target.value = target.value.replace(/\D/g, '').replace(/(\d{4})(?=\d)/g, '$1 ');
  });

  // Un link può proporre frequenza e importo: /dona/campagna?frequency=month&amount=25
  const query = new URLSearchParams(window.location.search);
  const frequency = $$('input[name="frequency"]').find((input) => input.value === query.get('frequency'));
  if (frequency) frequency.checked = true;
  if (/^\d+([.,]\d{1,2})?$/.test(query.get('amount') || '')) {
    const cents = String(Math.round(Number(query.get('amount').replace(',', '.')) * 100));
    const choices = [...amounts().querySelectorAll('input')];
    const match = choices.find((input) => input.value === cents);
    (match || choices.at(-1)).checked = true;
    if (!match) byId('amount').value = query.get('amount').replace('.', ',');
  }

  form.hidden = false;
  refresh();
})();
