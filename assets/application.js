(function () {
    "use strict";

    function request(path, body) {
        return fetch(cvaConfig.apiUrl + path, {
            method: "POST",
            headers: { "X-WP-Nonce": cvaConfig.nonce },
            body: body
        }).then(function (response) {
            return response.json().then(function (data) {
                if (!response.ok) {
                    throw new Error(data.message || "The request could not be completed.");
                }
                return data;
            });
        });
    }

    function setMessage(form, message, isError) {
        var element = form.querySelector(".cva-message");
        element.textContent = message;
        element.classList.toggle("is-error", !!isError);
        element.classList.toggle("is-success", !isError);
    }

    document.querySelectorAll('input[data-numeric-only="true"]').forEach(function (input) {
        input.addEventListener("input", function () {
            input.value = input.value.replace(/[^0-9]/g, "").slice(0, Number(input.maxLength));
        });
    });

    function wrapPdfText(value, maxLength) {
        var text = String(value).normalize("NFKD").replace(/[\u0300-\u036f]/g, "").replace(/[^\x20-\x7e]/g, "?");
        var words = text.split(/\s+/);
        var lines = [];
        var line = "";
        words.forEach(function (word) {
            while (word.length > maxLength) {
                if (line) {
                    lines.push(line);
                    line = "";
                }
                lines.push(word.slice(0, maxLength));
                word = word.slice(maxLength);
            }
            if (line && (line.length + word.length + 1) > maxLength) {
                lines.push(line);
                line = word;
            } else {
                line += (line ? " " : "") + word;
            }
        });
        if (line) {
            lines.push(line);
        }
        return lines;
    }

    function createPdf(lines) {
        var pages = [];
        for (var start = 0; start < lines.length; start += 48) {
            pages.push(lines.slice(start, start + 48));
        }
        if (!pages.length) {
            pages.push([]);
        }

        var objects = [];
        objects[1] = "<< /Type /Catalog /Pages 2 0 R >>";
        objects[2] = "<< /Type /Pages /Kids [" +
            pages.map(function (page, index) { return (4 + index * 2) + " 0 R"; }).join(" ") +
            "] /Count " + pages.length + " >>";
        objects[3] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>";

        pages.forEach(function (page, index) {
            var pageId = 4 + index * 2;
            var contentId = pageId + 1;
            var content = "BT\n/F1 11 Tf\n50 750 Td\n14 TL\n";
            page.forEach(function (line, lineIndex) {
                if (lineIndex) {
                    content += "T*\n";
                }
                content += "(" + line.replace(/([\\()])/g, "\\$1") + ") Tj\n";
            });
            content += "ET";
            objects[pageId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] " +
                "/Resources << /Font << /F1 3 0 R >> >> /Contents " + contentId + " 0 R >>";
            objects[contentId] = "<< /Length " + content.length + " >>\nstream\n" + content + "\nendstream";
        });

        var pdf = "%PDF-1.4\n";
        var offsets = [0];
        for (var objectId = 1; objectId < objects.length; objectId += 1) {
            offsets[objectId] = pdf.length;
            pdf += objectId + " 0 obj\n" + objects[objectId] + "\nendobj\n";
        }
        var xrefOffset = pdf.length;
        pdf += "xref\n0 " + objects.length + "\n0000000000 65535 f \n";
        for (var offsetIndex = 1; offsetIndex < objects.length; offsetIndex += 1) {
            pdf += ("0000000000" + offsets[offsetIndex]).slice(-10) + " 00000 n \n";
        }
        pdf += "trailer\n<< /Size " + objects.length + " /Root 1 0 R >>\nstartxref\n" + xrefOffset + "\n%%EOF";
        return pdf;
    }

    document.querySelectorAll(".cva-application-form").forEach(function (form) {
        var note = form.querySelector(".cva-payment-note");
        var pricedSelect = form.querySelector("select[data-prices]");
        if (!note || !pricedSelect) {
            return;
        }
        var prices;
        try {
            prices = JSON.parse(pricedSelect.dataset.prices);
        } catch (error) {
            return;
        }
        function updatePrice() {
            var amount = Object.prototype.hasOwnProperty.call(prices, pricedSelect.value)
                ? prices[pricedSelect.value]
                : note.dataset.baseAmount;
            note.textContent = "A required payment of " + note.dataset.currency + " " + Number(amount).toFixed(2) +
                " will be collected securely by Razorpay.";
        }
        pricedSelect.addEventListener("change", updatePrice);
        form.addEventListener("reset", function () {
            window.setTimeout(updatePrice, 0);
        });
    });

    document.querySelectorAll(".cva-application-form").forEach(function (form) {
        form.addEventListener("submit", function (event) {
            event.preventDefault();
            if (!form.reportValidity()) {
                return;
            }
            var submit = form.querySelector('[type="submit"]');
            var redirecting = false;
            function redirectTo(url) {
                if (!url || redirecting) {
                    return false;
                }
                redirecting = true;
                window.location.assign(url);
                return true;
            }
            submit.disabled = true;
            setMessage(form, "Creating secure payment...", false);
            var body = new FormData(form);
            request("order", body).then(function (order) {
                if (typeof Razorpay === "undefined") {
                    throw new Error("The Razorpay checkout could not be loaded. Please try again.");
                }
                var checkout = new Razorpay({
                    key: order.key_id,
                    amount: order.amount,
                    currency: order.currency,
                    name: cvaConfig.name,
                    order_id: order.order_id,
                    handler: function (payment) {
                        var confirmation = new FormData();
                        confirmation.append("token", order.token);
                        confirmation.append("razorpay_payment_id", payment.razorpay_payment_id);
                        confirmation.append("razorpay_order_id", payment.razorpay_order_id);
                        confirmation.append("razorpay_signature", payment.razorpay_signature);
                        setMessage(form, "Verifying payment and submitting your application...", false);
                        request("confirm", confirmation).then(function (result) {
                            if (redirectTo(cvaConfig.successRedirectUrl)) {
                                return;
                            }
                            form.reset();
                            setMessage(form, "Application submitted. Your application ID is " + result.application_id + ". " +
                                (result.email_sent ? "A confirmation email has been sent." : "We could not send the confirmation email; please save your application ID.") +
                                (result.documents_saved ? "" : " We could not finish storing one of your documents; please contact support and provide your application ID."), false);
                        }).catch(function (error) {
                            setMessage(form, error.message, true);
                            submit.disabled = false;
                        });
                    },
                    modal: {
                        ondismiss: function () {
                            if (redirectTo(cvaConfig.failureRedirectUrl)) {
                                return;
                            }
                            setMessage(form, "Payment was not completed. Your application has not been submitted.", true);
                            submit.disabled = false;
                        }
                    },
                    theme: { color: "#174a3b" }
                });
                checkout.on("payment.failed", function (failure) {
                    if (redirectTo(cvaConfig.failureRedirectUrl)) {
                        return;
                    }
                    setMessage(form, failure.error && failure.error.description ? failure.error.description : "Payment failed. Please try again.", true);
                    submit.disabled = false;
                });
                checkout.open();
            }).catch(function (error) {
                setMessage(form, error.message, true);
                submit.disabled = false;
            });
        });
    });

    document.querySelectorAll(".cva-status-form").forEach(function (form) {
        form.addEventListener("submit", function (event) {
            event.preventDefault();
            if (!form.reportValidity()) {
                return;
            }
            var submit = form.querySelector('[type="submit"]');
            var resultElement = form.querySelector(".cva-result");
            submit.disabled = true;
            resultElement.textContent = "";
            setMessage(form, "Checking application status...", false);
            var body = new FormData(form);
            request("lookup", body).then(function (result) {
                var heading = document.createElement("h3");
                heading.textContent = "Application " + result.application_id;
                var status = document.createElement("p");
                status.textContent = "Status: " + result.status.replace(/_/g, " ");
                resultElement.appendChild(heading);
                resultElement.appendChild(status);
                if (result.details) {
                    var list = document.createElement("dl");
                    result.details.forEach(function (item) {
                        var term = document.createElement("dt");
                        var value = document.createElement("dd");
                        term.textContent = item.label;
                        value.textContent = item.value;
                        list.appendChild(term);
                        list.appendChild(value);
                    });
                    resultElement.appendChild(list);
                    var download = document.createElement("button");
                    download.type = "button";
                    download.textContent = "Download application details";
                    download.addEventListener("click", function () {
                        var lines = wrapPdfText("Application " + result.application_id, 88)
                            .concat(wrapPdfText("Status: approved", 88), [""]);
                        result.details.forEach(function (item) {
                            lines = lines.concat(wrapPdfText(item.label + ": " + item.value, 88));
                        });
                        var link = document.createElement("a");
                        link.href = URL.createObjectURL(new Blob([createPdf(lines)], { type: "application/pdf" }));
                        link.download = result.application_id + "-details.pdf";
                        link.click();
                        window.setTimeout(function () { URL.revokeObjectURL(link.href); }, 1000);
                    });
                    resultElement.appendChild(download);
                }
                setMessage(form, "Application status found.", false);
            }).catch(function (error) {
                setMessage(form, error.message, true);
            }).finally(function () {
                submit.disabled = false;
            });
        });
    });

    document.querySelectorAll('input[type="file"][data-max-size]').forEach(function (input) {
        input.addEventListener("change", function () {
            if (input.files.length && input.files[0].size > Number(input.dataset.maxSize)) {
                input.setCustomValidity("Each file must be 10 MB or smaller.");
            } else {
                input.setCustomValidity("");
            }
        });
    });
}());
