document.addEventListener('keydown', (event) => {
  if (event.key === '/' && document.activeElement.tagName !== 'INPUT' && document.activeElement.tagName !== 'TEXTAREA') {
    const firstInput = document.querySelector('input:not([type="hidden"]), textarea');
    if (firstInput) {
      event.preventDefault();
      firstInput.focus();
    }
  }
});

// The clipboard is only available on HTTPS and localhost.
const copyButton = document.querySelector('[data-copy]');
if (copyButton && navigator.clipboard) {
  const label = copyButton.querySelector('[data-label]');
  const copyText = label.textContent;
  const token = document.getElementById(copyButton.dataset.copy);
  let timer;
  copyButton.hidden = false;
  copyButton.addEventListener('click', async () => {
    try {
      await navigator.clipboard.writeText(token.textContent);
    } catch {
      // Blocked by the browser: select the token so that it can be copied by hand.
      getSelection().selectAllChildren(token);
      return;
    }
    label.textContent = copyButton.dataset.copied;
    clearTimeout(timer);
    timer = setTimeout(() => { label.textContent = copyText; }, 3000);
  });
}
