(function () {
    "use strict";
    var table = document.querySelector("#cva-fields-table tbody");
    if (!table) {
        return;
    }

    function bindRow(row) {
        var type = row.querySelector('[data-key="type"]');
        var maxDigits = row.querySelector('[data-key="max_digits"]');
        function updatePhoneDigits() {
            maxDigits.disabled = type.value !== "phone";
        }
        type.addEventListener("change", updatePhoneDigits);
        updatePhoneDigits();

        row.querySelector(".cva-up").addEventListener("click", function () {
            var previous = row.previousElementSibling;
            if (previous) {
                table.insertBefore(row, previous);
                renumberRows();
            }
        });
        row.querySelector(".cva-down").addEventListener("click", function () {
            var next = row.nextElementSibling;
            if (next) {
                table.insertBefore(next, row);
                renumberRows();
            }
        });
        row.querySelector(".cva-remove").addEventListener("click", function () {
            row.remove();
            renumberRows();
        });
    }

    function renumberRows() {
        table.querySelectorAll(".cva-field-row").forEach(function (row, index) {
            row.querySelectorAll("[data-key]").forEach(function (control) {
                control.name = "fields[" + index + "][" + control.dataset.key + "]";
            });
        });
    }

    table.querySelectorAll(".cva-field-row").forEach(bindRow);
    document.querySelector("#cva-add-field").addEventListener("click", function () {
        var row = document.createElement("tr");
        row.className = "cva-field-row";
        row.innerHTML = '<td><input class="regular-text" data-key="label" required></td>' +
            '<td><input data-key="slug" required pattern="[A-Za-z0-9_-]+"></td>' +
            '<td><select data-key="type"><option value="text">Text</option><option value="textarea">Long text</option>' +
            '<option value="email">Email</option><option value="phone">Phone</option><option value="number">Number</option>' +
            '<option value="date">Calendar / date</option><option value="select">Dropdown</option><option value="checkbox">Checkbox</option>' +
            '<option value="file">File upload</option></select></td>' +
            '<td><textarea data-key="options" rows="2"></textarea></td>' +
            '<td><textarea data-key="prices" rows="2" placeholder="Tourist = 1000&#10;Business = 2000"></textarea></td>' +
            '<td><input data-key="max_digits" type="number" min="6" max="25" step="1" aria-label="Phone field maximum digits"></td>' +
            '<td><input data-key="required" type="checkbox" value="1" aria-label="Required"></td>' +
            '<td><button type="button" class="button cva-up" aria-label="Move up">↑</button> ' +
            '<button type="button" class="button cva-down" aria-label="Move down">↓</button> ' +
            '<button type="button" class="button-link-delete cva-remove">Remove</button></td>';
        table.appendChild(row);
        bindRow(row);
        renumberRows();
    });

    document.querySelector("#cva-settings-form").addEventListener("submit", renumberRows);
}());
