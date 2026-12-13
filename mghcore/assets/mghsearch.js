(function () {
    'use strict';

    var DEFAULT_MESSAGE = '静的 HTML 版ではサイト内検索は利用できません。';

    document.addEventListener('submit', function (ev) {
        var form = ev.target;
        if (!form || !form.matches || !form.matches('form[data-mgh-static-search="1"]')) {
            return;
        }
        ev.preventDefault();
        var message = form.getAttribute('data-static-message') || DEFAULT_MESSAGE;
        window.alert(message);
    });
})();
