(function () {
    'use strict';

    var selected = document.getElementById('yatoon-language-order-selected');
    var available = document.getElementById('yatoon-language-order-available');
    if (!selected || !available) return;

    function refresh() {
        [selected, available].forEach(function (list) {
            var items = Array.prototype.slice.call(list.querySelectorAll('.yatoon-language-order-item'));
            items.forEach(function (item, index) {
                var checkbox = item.querySelector('input[type="checkbox"]');
                var buttons = item.querySelectorAll('[data-yatoon-language-move]');
                item.classList.toggle('is-available', list === available);
                buttons.forEach(function (button) {
                    var direction = button.getAttribute('data-yatoon-language-move');
                    button.disabled = list === available || (direction === 'up' ? index === 0 : index === items.length - 1);
                });
                if (checkbox) checkbox.checked = list === selected;
            });
        });
    }

    [selected, available].forEach(function (list) {
        list.addEventListener('change', function (event) {
            if (!event.target.matches('input[type="checkbox"]')) return;
            var item = event.target.closest('.yatoon-language-order-item');
            (event.target.checked ? selected : available).appendChild(item);
            refresh();
        });
    });

    selected.addEventListener('click', function (event) {
        var button = event.target.closest('[data-yatoon-language-move]');
        if (!button || button.disabled) return;
        var item = button.closest('.yatoon-language-order-item');
        var direction = button.getAttribute('data-yatoon-language-move');
        if (direction === 'up' && item.previousElementSibling) {
            selected.insertBefore(item, item.previousElementSibling);
        } else if (direction === 'down' && item.nextElementSibling) {
            selected.insertBefore(item.nextElementSibling, item);
        }
        refresh();
    });

    refresh();
})();
