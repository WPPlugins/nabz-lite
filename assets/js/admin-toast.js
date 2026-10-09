/* Shared by the Lite and Premium admin screens. */
(function () {
    'use strict';

    function showRequestError() {
        var config = window.NabzAdminToast || {};
        if (config.errorMessage) window.nbzToast(config.errorMessage, 'error');
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', showRequestError);
    } else {
        showRequestError();
    }
}());
