const fs = require("fs");
const path = require("path");

const file = path.join(__dirname, "motivational-quotes.json");
const raw = fs.readFileSync(file, "utf8");
const quotes = JSON.parse(raw);

if (!Array.isArray(quotes)) {
  throw new Error("Quotes file must be a JSON array.");
}

const seen = new Set();
const near = [];
let attributed = 0;
let longQuotes = 0;

for (const [index, quote] of quotes.entries()) {
  if (!quote || typeof quote !== "object") {
    throw new Error("Invalid quote at index " + index);
  }
  if (typeof quote.text !== "string" || quote.text.trim() === "") {
    throw new Error("Missing text at index " + index);
  }
  if (!(quote.author === null || typeof quote.author === "string")) {
    throw new Error("Invalid author at index " + index);
  }
  if (quote.text.length > 140) {
    longQuotes += 1;
  }
  const key = quote.text.toLowerCase().replace(/[^a-z0-9]+/g, " ").trim();
  if (seen.has(key)) {
    throw new Error("Duplicate quote: " + quote.text);
  }
  seen.add(key);
  if (quote.author) {
    attributed += 1;
  }
}

const texts = quotes.map((quote) => quote.text.toLowerCase());
for (let i = 0; i < texts.length; i += 1) {
  for (let j = i + 1; j < texts.length; j += 1) {
    if (texts[i].includes(texts[j]) || texts[j].includes(texts[i])) {
      near.push([quotes[i].text, quotes[j].text]);
    }
  }
}

console.log(JSON.stringify({
  count: quotes.length,
  attributed,
  unattributed: quotes.length - attributed,
  longQuotes,
  nearDuplicates: near.length,
  nearSample: near.slice(0, 8),
}, null, 2));

if (quotes.length < 300) {
  process.exit(1);
}
