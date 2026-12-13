// Carrinho fluido: adiciona sem sair do catálogo, mostra confirmação discreta e atualiza as contagens.
(function () {
  const region = document.getElementById('toast-region');
  function toast(message, isError) {
    if (!region) return;
    const el = document.createElement('div');
    el.className = 'toast' + (isError ? ' toast-error' : '');
    el.textContent = message;
    region.appendChild(el);
    setTimeout(() => el.classList.add('toast-out'), 2600);
    setTimeout(() => el.remove(), 3200);
  }
  function setCount(count) {
    document.querySelectorAll('.cart-count').forEach(el => { el.textContent = String(count); });
  }
  document.querySelectorAll('.stepper').forEach(box => {
    const input = box.querySelector('input');
    const clamp = v => Math.max(1, Math.min(parseInt(input.max || '99', 10), v));
    box.querySelector('.step-minus').addEventListener('click', () => { input.value = clamp((parseInt(input.value, 10) || 1) - 1); });
    box.querySelector('.step-plus').addEventListener('click', () => { input.value = clamp((parseInt(input.value, 10) || 1) + 1); });
  });
  document.querySelectorAll('.js-add-form').forEach(form => {
    form.addEventListener('submit', async event => {
      if (!window.fetch) return; // sem JavaScript moderno, o envio normal volta para esta página
      event.preventDefault();
      const button = form.querySelector('button[type=submit]');
      button.disabled = true;
      try {
        const response = await fetch(form.action, { method: 'POST', body: new FormData(form), headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const data = await response.json();
        toast(data.message || (data.ok ? 'Adicionado ao carrinho.' : 'Não foi possível adicionar.'), !data.ok);
        if (typeof data.count === 'number') setCount(data.count);
        if (data.ok) {
          const badge = form.querySelector('[data-in-cart]');
          if (badge) { badge.hidden = false; badge.querySelector('b').textContent = data.line_qty; }
          form.querySelector('input[name=qty]').value = 1;
        }
      } catch (error) {
        toast('Sem conexão. Tente novamente.', true);
      } finally {
        button.disabled = false;
      }
    });
  });
})();
