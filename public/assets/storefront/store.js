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
