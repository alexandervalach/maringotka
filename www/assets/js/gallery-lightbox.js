(() => {
  'use strict';

  const dialog = document.querySelector('[data-gallery-lightbox]');
  const links = Array.from(document.querySelectorAll('[data-gallery-link]'));
  if (!(dialog instanceof HTMLDialogElement) || links.length === 0) return;

  const image = dialog.querySelector('[data-gallery-image]');
  const counter = dialog.querySelector('[data-gallery-counter]');
  const closeButton = dialog.querySelector('[data-gallery-close]');
  const previousButton = dialog.querySelector('[data-gallery-prev]');
  const nextButton = dialog.querySelector('[data-gallery-next]');
  if (!image || !counter || !closeButton || !previousButton || !nextButton) return;

  let currentIndex = 0;
  let opener = null;

  function show(index) {
    currentIndex = (index + links.length) % links.length;
    const link = links[currentIndex];
    const thumbnail = link.querySelector('img');
    image.src = link.href;
    image.alt = thumbnail?.alt || '';
    counter.textContent = `${currentIndex + 1} / ${links.length}`;
    previousButton.hidden = links.length < 2;
    nextButton.hidden = links.length < 2;
  }

  links.forEach((link, index) => {
    link.addEventListener('click', (event) => {
      if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
      if (typeof dialog.showModal !== 'function') return;
      event.preventDefault();
      opener = link;
      show(index);
      if (!dialog.open) dialog.showModal();
      closeButton.focus();
    });
  });

  closeButton.addEventListener('click', () => dialog.close());
  previousButton.addEventListener('click', () => show(currentIndex - 1));
  nextButton.addEventListener('click', () => show(currentIndex + 1));
  dialog.addEventListener('click', (event) => {
    if (event.target === dialog) dialog.close();
  });
  dialog.addEventListener('keydown', (event) => {
    if (event.key === 'ArrowLeft' && links.length > 1) {
      event.preventDefault();
      show(currentIndex - 1);
    } else if (event.key === 'ArrowRight' && links.length > 1) {
      event.preventDefault();
      show(currentIndex + 1);
    }
  });
  dialog.addEventListener('close', () => {
    image.removeAttribute('src');
    opener?.focus();
    opener = null;
  });
})();
