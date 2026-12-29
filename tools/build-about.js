#!/usr/bin/env node
/* Builds about.html from tools/about.template.html.
 *
 *   node tools/build-about.js
 *
 * Bakes js/about-defaults.js into the page with the same render functions
 * the browser uses (js/about-page.js), so the page works, and is fully
 * readable by search engines and AI tools, before any script runs. The nav,
 * mobile menu, footer and Meta Pixel block are copied from index.html so
 * they never drift. Social links and the contact email are read from the
 * live site settings; if that fails, the build stops instead of baking
 * placeholders.
 */
"use strict";
const fs = require("fs");
const path = require("path");
const vm = require("vm");

const ROOT = path.join(__dirname, "..");
const read = (f) => fs.readFileSync(path.join(ROOT, f), "utf8").replace(/\r\n/g, "\n");

const sandbox = { window: {} };
vm.runInNewContext(read("js/about-defaults.js"), sandbox);
const D = sandbox.window.SHAHEDIN_ABOUT_DEFAULTS;
const A = require(path.join(ROOT, "js/about-page.js"));
let d = A.merge(D, null);

function between(src, start, end, label) {
  const i = src.indexOf(start);
  const j = i < 0 ? -1 : src.indexOf(end, i);
  if (i < 0 || j < 0) throw new Error("index.html: could not find the " + label);
  return src.slice(i, j + end.length);
}

async function rest(q) {
  const res = await fetch("https://api.shahedin.com/rest", {
    method: "POST",
    headers: { "Content-Type": "application/json", Origin: "https://www.shahedin.com" },
    body: JSON.stringify(Object.assign({ method: "select", filters: [], order: [] }, q)),
  });
  if (!res.ok) throw new Error("the live site answered " + res.status + " for " + q.table);
  return res.json();
}

/* What Shahedin saved in the admin panel is baked in, so visitors and search
   engines get it in the first paint instead of the defaults flipping over. */
async function saved() {
  const json = await rest({ table: "home_content", columns: "value", filters: [["key", "eq", "about_page"]], single: "maybe" });
  return json.data && json.data.value ? json.data.value : null;
}

async function settings() {
  const json = await rest({ table: "site_settings", columns: "key,value" });
  const out = {};
  (json.data || []).forEach((r) => (out[r.key] = r.value || {}));
  if (!out.social || !out.contact) throw new Error("could not read the live site settings");
  return out;
}

(async () => {
  const s = await settings();
  d = A.merge(D, await saved());
  const index = read("index.html");
  const activate = (html) =>
    html
      .replace(/class="nav-link active" data-page="index.html"/g, 'class="nav-link" data-page="index.html"')
      .replace(/class="nav-link" data-page="about.html"/g, 'class="nav-link active" aria-current="page" data-page="about.html"');
  const blocks = {
    nav: activate(between(index, '<nav class="site-nav"', "</nav>", "site nav")),
    mobile: activate(index.slice(index.indexOf('<div class="mobile-menu">'), index.indexOf("<main")).trim()),
    footer: between(index, '<footer class="site-footer">', "</footer>", "footer"),
    pixel: between(index, "<!-- Meta Pixel Code", "<!-- End Meta Pixel Code -->", "Meta Pixel block"),
  };
  if (!blocks.mobile.startsWith('<div class="mobile-menu">')) throw new Error("index.html: could not find the mobile menu");
  if (!blocks.nav.includes('data-page="about.html"')) throw new Error("index.html nav has no About link");

  const html = read("tools/about.template.html")
    .replace(/^<!-- about\.html is BUILT[\s\S]*?-->\n/m, "<!-- Built by tools/build-about.js from tools/about.template.html. Do not edit by hand. -->\n")
    .replace(/\{\{(\w+)(?::(\w+))?\}\}/g, (m, kind, key) => {
      switch (kind) {
        case "t": return A.esc(d[key]);
        case "href": return A.esc(A.safeHref(d[key]) || "/");
        case "abs": return A.esc(A.absUrl(d[key]));
        case "list": return A.LISTS[key](d);
        case "sig": return A.listSig(key, d);
        case "social": return A.esc(s.social[key] || "");
        case "contact": return A.esc(s.contact[key] || "");
        case "jsonld": return A.jsonLd(d, s.social);
        case "nav": case "mobile": case "footer": case "pixel": return blocks[kind];
        default: throw new Error("unknown placeholder " + m);
      }
    });
  if (/\{\{/.test(html)) throw new Error("a placeholder was left in the page");
  fs.writeFileSync(path.join(ROOT, "about.html"), html);
  console.log("about.html built (" + Math.round(html.length / 1024) + " KB)");
})().catch((e) => {
  console.error("build failed: " + e.message);
  process.exit(1);
});
