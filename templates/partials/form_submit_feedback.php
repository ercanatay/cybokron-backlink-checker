<script>
  (() => {
    const appendLoadingSuffix = (label) => /\.\.\.$/.test(label) ? label : `${label}...`;

    const setLoadingState = (submitter) => {
      submitter.disabled = true;
      submitter.setAttribute('aria-disabled', 'true');

      if (submitter.tagName !== 'BUTTON') {
        submitter.value = appendLoadingSuffix((submitter.value || '').trim());
        return;
      }

      // Only the label changes: replacing the button text would delete its icon.
      const label = submitter.querySelector('[data-label]') || submitter;
      if (label.childElementCount === 0) {
        label.textContent = appendLoadingSuffix((label.textContent || '').trim());
      }

      if (!submitter.classList.contains('btn')) {
        submitter.style.opacity = '0.7';
        submitter.style.cursor = 'wait';
      } else if (!submitter.querySelector('svg')) {
        const spinner = document.createElement('span');
        spinner.className = 'spin';
        spinner.setAttribute('aria-hidden', 'true');
        submitter.prepend(spinner);
      }
    };

    // Bubble phase, so that a listener on the form can still cancel the submission.
    document.addEventListener('submit', (event) => {
      const form = event.target;
      if (event.defaultPrevented || !(form instanceof HTMLFormElement)) {
        return;
      }

      const method = (form.getAttribute('method') || 'get').toLowerCase();
      if (method !== 'post') {
        return;
      }

      if (form.dataset.submitting === 'true') {
        event.preventDefault();
        return;
      }

      form.dataset.submitting = 'true';
      form.setAttribute('aria-busy', 'true');

      // The submitter can be outside the form, for example in a confirmation dialog.
      const submitter = event.submitter && event.submitter.form === form
        ? event.submitter
        : form.querySelector('button[type="submit"], input[type="submit"]');
      if (submitter) {
        setLoadingState(submitter);
      }
    });

    // Confirmation opens on click, before any submit event, so the form is not locked while the dialog is open.
    document.addEventListener('click', (event) => {
      const opener = event.target.closest('[data-confirm]');
      if (opener) {
        const dialog = document.getElementById(opener.dataset.confirm);
        if (dialog && typeof dialog.showModal === 'function') {
          event.preventDefault();
          dialog.showModal();
        }
        return;
      }

      const closer = event.target.closest('[data-dialog-close]');
      if (closer) {
        closer.closest('dialog').close();
      }
    });
  })();
</script>
