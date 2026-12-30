(function () {
    "use strict";

    var STORAGE_KEY = "feeder_last_quote_index";

    function hidePreloader() {
        var preloader = document.getElementById("preloader");
        if (preloader) {
            preloader.style.display = "none";
        }
    }

    function readLastIndex() {
        try {
            var raw = sessionStorage.getItem(STORAGE_KEY);
            var parsed = Number.parseInt(raw, 10);
            return Number.isInteger(parsed) ? parsed : -1;
        } catch (error) {
            return -1;
        }
    }

    function writeLastIndex(index) {
        try {
            sessionStorage.setItem(STORAGE_KEY, String(index));
        } catch (error) {
            // Ignore storage failures; quote selection can continue.
        }
    }

    function isValidQuote(entry) {
        return entry
            && typeof entry === "object"
            && typeof entry.text === "string"
            && entry.text.trim() !== ""
            && (entry.author === null || typeof entry.author === "string");
    }

    function pickQuote(quotes) {
        if (!Array.isArray(quotes) || quotes.length === 0) {
            return null;
        }

        var valid = [];
        for (var i = 0; i < quotes.length; i += 1) {
            if (isValidQuote(quotes[i])) {
                valid.push({ index: i, quote: quotes[i] });
            }
        }

        if (valid.length === 0) {
            return null;
        }

        var lastIndex = readLastIndex();
        var pool = valid;
        if (valid.length > 1) {
            pool = valid.filter(function (item) {
                return item.index !== lastIndex;
            });
            if (pool.length === 0) {
                pool = valid;
            }
        }

        var selected = pool[Math.floor(Math.random() * pool.length)];
        writeLastIndex(selected.index);
        return selected.quote;
    }

    function renderQuote(quote) {
        var preloader = document.getElementById("preloader");
        if (!preloader || !quote) {
            return;
        }

        var block = preloader.querySelector(".feeder-preloader__quote");
        var text = preloader.querySelector(".feeder-preloader__quote-text");
        var author = preloader.querySelector(".feeder-preloader__quote-author");

        if (!block || !text || !author) {
            return;
        }

        text.textContent = quote.text.trim();

        var attribution = typeof quote.author === "string" ? quote.author.trim() : "";
        if (attribution !== "") {
            author.textContent = attribution;
            author.hidden = false;
        } else {
            author.textContent = "";
            author.hidden = true;
        }

        block.hidden = false;
    }

    function loadQuote() {
        var preloader = document.getElementById("preloader");
        if (!preloader) {
            return;
        }

        var quotesUrl = preloader.getAttribute("data-quotes-url");
        if (!quotesUrl || typeof fetch !== "function") {
            return;
        }

        fetch(quotesUrl, { credentials: "same-origin", cache: "force-cache" })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error("Quote collection unavailable");
                }
                return response.json();
            })
            .then(function (payload) {
                var quotes = Array.isArray(payload) ? payload : payload && payload.quotes;
                renderQuote(pickQuote(quotes));
            })
            .catch(function () {
                // Keep the animated wordmark visible without a quote.
            });
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", loadQuote);
    } else {
        loadQuote();
    }

    window.addEventListener("load", hidePreloader);
    if (document.readyState === "complete") {
        hidePreloader();
    }
})();
