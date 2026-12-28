// Adds to the cart without leaving the page. If anything goes wrong, the form is sent the normal way.
document.addEventListener('submit', async (event) => {
  const form = event.target;
  if (!form.matches('form[data-add]')) return;
  event.preventDefault();
  const button = form.querySelector('button');
  button.disabled = true;
  try {
    const response = await fetch(form.action, { method: 'POST', body: new FormData(form), headers: { Accept: 'application/json' } });
    if (!response.ok) throw new Error(response.status);
    const cart = await response.json();
    const count = document.querySelector('[data-cart-count]');
    count.textContent = cart.count;
    count.hidden = !cart.count;
    document.querySelector('[data-cart-total]').textContent = cart.total;
    const toast = document.querySelector('.toast');
    toast.hidden = false;
    toast.firstElementChild.textContent = cart.problem || 'Added to cart';
    clearTimeout(toast.timer);
    toast.timer = setTimeout(() => { toast.hidden = true; }, 4000);
    button.disabled = false;
  } catch {
    button.disabled = false;
    form.submit();
  }
});
// A menu closes when the visitor clicks elsewhere, picks a link or presses Escape.
const closeMenus = (except) => document.querySelectorAll('.menu[open],.all[open]').forEach((menu) => { if (menu !== except) menu.open = false; });
document.addEventListener('click', (event) => closeMenus(event.target.closest('nav a') ? null : event.target.closest('details')));
document.addEventListener('keydown', (event) => { if (event.key === 'Escape') closeMenus(null); });
// A quantity box gets minus and plus buttons (big enough for a thumb). A change goes through the same form as typing the number.
document.documentElement.classList.add('js');
document.querySelectorAll('input[type=number][name=count]').forEach((input) => {
  const box = document.createElement('span');
  box.className = 'qty';
  const make = (text, label, step) => {
    const button = document.createElement('button');
    button.type = 'button';
    button.textContent = text;
    button.setAttribute('aria-label', `${label} ${input.getAttribute('aria-label') || 'quantity'}`);
    button.addEventListener('click', () => {
      const next = Math.min(+input.max || 99, Math.max(1, (parseInt(input.value, 10) || 1) + step));
      if (next === +input.value) return;
      input.value = next;
      input.dispatchEvent(new Event('change', { bubbles: true }));
      sync();
    });
    return button;
  };
  const minus = make('−', 'Less', -1);
  const plus = make('+', 'More', 1);
  const sync = () => { minus.disabled = (parseInt(input.value, 10) || 1) <= 1; plus.disabled = (parseInt(input.value, 10) || 1) >= (+input.max || 99); };
  input.addEventListener('input', sync);
  input.parentNode.insertBefore(box, input);
  box.append(minus, input, plus);
  sync();
});
