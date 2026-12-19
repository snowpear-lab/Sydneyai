!function () {
    const dialog = document.querySelector('.shop-notice-dialog');
    if (!dialog || dialog.open) return;

    const closeButton = dialog.querySelector('.shop-notice-dialog__close');
    closeButton.addEventListener('click', () => {
        if (typeof dialog.close === 'function') dialog.close();
        else dialog.removeAttribute('open');
    });

    if (typeof dialog.showModal === 'function') dialog.showModal();
    else dialog.setAttribute('open', '');
}();
