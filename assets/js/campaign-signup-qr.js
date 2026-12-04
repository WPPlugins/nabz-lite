(function () {
    var button = document.getElementById('nabz-signup-qr');
    var link = document.getElementById('nabz-signup-link');
    if (!button || !link || typeof window.qrcode !== 'function') return;

    try {
        var code = window.qrcode(0, 'M');
        code.addData(link.href);
        code.make();
        var size = 6;
        var margin = 4;
        var modules = code.getModuleCount();
        var canvas = document.createElement('canvas');
        canvas.width = canvas.height = (modules + margin * 2) * size;
        var context = canvas.getContext('2d');
        context.fillStyle = '#fff';
        context.fillRect(0, 0, canvas.width, canvas.height);
        context.fillStyle = '#162820';
        for (var row = 0; row < modules; row++) {
            for (var column = 0; column < modules; column++) {
                if (code.isDark(row, column)) {
                    context.fillRect((column + margin) * size, (row + margin) * size, size, size);
                }
            }
        }
        button.href = canvas.toDataURL('image/png');
        button.hidden = false;
    } catch (error) {
        // The same membership URL remains available for copying and sharing.
    }
})();
