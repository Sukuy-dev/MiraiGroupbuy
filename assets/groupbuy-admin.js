(function () {
    'use strict';

    var addBtn = document.getElementById('gb-tier-add');
    var wrap = document.getElementById('gb-tiers');
    if (!addBtn || !wrap) return;

    function buildRow() {
        var row = document.createElement('div');
        row.className = 'gb-tier-row';

        var size = document.createElement('input');
        size.type = 'number';
        size.name = 'size[]';
        size.className = 'text';
        size.min = '2';
        size.placeholder = '人数';
        size.style.width = '120px';

        var price = document.createElement('input');
        price.type = 'text';
        price.name = 'price[]';
        price.className = 'text';
        price.placeholder = '价格';
        price.style.width = '160px';

        var del = document.createElement('button');
        del.type = 'button';
        del.className = 'btn btn-xs btn-warn';
        del.textContent = '删除';
        del.addEventListener('click', function () {
            row.parentNode.removeChild(row);
        });

        row.appendChild(size);
        row.appendChild(price);
        row.appendChild(del);
        return row;
    }

    Array.prototype.forEach.call(wrap.querySelectorAll('.gb-tier-row'), function (row) {
        var del = row.querySelector('.gb-tier-del');
        if (del) {
            del.removeAttribute('onclick');
            del.addEventListener('click', function () {
                row.parentNode.removeChild(row);
            });
        }
    });

    addBtn.addEventListener('click', function () {
        wrap.appendChild(buildRow());
    });
})();
