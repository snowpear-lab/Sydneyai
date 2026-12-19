!function () {
    const notice = document.querySelector('.agent-notice');
    if (!notice) return;
    const close = notice.querySelector('.agent-notice__close');
    const previousFocus = document.activeElement;
    const dismiss = function () {
        notice.hidden = true;
        document.removeEventListener('keydown', onKeydown);
        if (previousFocus && typeof previousFocus.focus === 'function') previousFocus.focus();
    };
    const onKeydown = function (event) {
        if (event.key === 'Escape') dismiss();
        if (event.key === 'Tab') {
            event.preventDefault();
            close.focus();
        }
    };
    close.addEventListener('click', dismiss);
    document.addEventListener('keydown', onKeydown);
    close.focus();
}();
