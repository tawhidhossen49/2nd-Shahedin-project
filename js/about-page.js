/* =========================================================
   about-page.js
   ---------------------------------------------------------
   The About page (about.html). Its content is saved by the
   admin panel (Admin -> About page) as home_content
   "about_page"; any field not saved yet falls back to
   js/about-defaults.js.

   The page arrives with the whole biography already in the
   HTML (built from the same render functions below by
   tools/build-about.js), so search engines and AI tools that
   never run scripts still read all of it. This script then
   swaps in what the admin saved, changing only what differs,
   so nothing flickers:
     · [data-ab-text="field"]   text
     · [data-ab-href="field"]   link (safe addresses only)
     · [data-ab-img] / [data-ab-alt]   the portrait
     · [data-ab-list="field"]   a list, redrawn only when its
                                data-ab-sig fingerprint changes
     · the structured data (schema.org Person, FAQ), the tab
       title and the description, for search engines.
   Elements with .reveal are never replaced, only their
   contents, so main.js's scroll reveal keeps working.

   Also loadable in Node (module.exports) for the build step.
   ========================================================= */
(function (root) {
  "use strict";

  const PAGE_URL = "https://www.shahedin.com/about";
  const CACHE_KEY = "about-page-cache";

  function esc(str) {
    return (str == null ? "" : String(str)).replace(/[&<>"']/g, (m) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[m]));
  }

  /* Short fingerprint of a value, so a list is only redrawn when it really
     changed (comparing innerHTML is unreliable: browsers re-serialise it). */
  function sig(value) {
    const s = JSON.stringify(value === undefined ? null : value);
    let h = 5381;
    for (let i = 0; i < s.length; i++) h = ((h << 5) + h + s.charCodeAt(i)) | 0;
    return (h >>> 0).toString(36);
  }

  /* Saved values win; anything missing, or of the wrong kind, uses the default. */
  function merge(defaults, saved) {
    const out = {};
    const s = saved && typeof saved === "object" ? saved : {};
    Object.keys(defaults).forEach((k) => {
      const d = defaults[k];
      const v = s[k];
      if (Array.isArray(d)) out[k] = Array.isArray(v) ? v : d;
      else out[k] = typeof v === "string" ? v : d;
    });
    if (!out.name.trim()) out.name = defaults.name; // the page is about someone
    return out;
  }

  // Search engines need full addresses; a photo stored as /assets/... gets the site in front.
  function absUrl(v) {
    const s = String(v || "").trim();
    if (/^https?:\/\//i.test(s)) return s;
    return /^\/(?!\/)/.test(s) ? "https://www.shahedin.com" + s : "";
  }

  /* Only addresses that cannot run script: /path, #anchor, http(s), mailto, tel. */
  function safeHref(v) {
    const s = String(v || "").trim();
    return /^(https?:\/\/|mailto:|tel:|\/(?!\/)|#)/i.test(s) ? s : "";
  }

  // Paragraph breaks typed as blank lines inside one box become paragraphs too.
  function paragraphs(list) {
    return (list || [])
      .flatMap((p) => String(p || "").split(/\n\s*\n/))
      .map((p) => p.trim())
      .filter(Boolean);
  }

  const BN = (s) => String(s).replace(/[0-9]/g, (n) => "০১২৩৪৫৬৭৮৯"[n]);
  const clean = (list, keys) => (list || []).filter((x) => x && keys.some((k) => String(x[k] || "").trim()));

  /* ---------- list renderers: data -> inner HTML ---------- */
  const LISTS = {
    facts: (d) =>
      clean(d.facts, ["label", "value"])
        .map((f) => `<div class="ab-fact"><dt>${esc(f.label)}</dt><dd>${esc(f.value)}</dd></div>`)
        .join(""),

    numbers: (d) =>
      clean(d.numbers, ["value", "label"])
        .map((n) => {
          const v = String(n.value || "").trim();
          // "950K+" -> 950 counts up, "K+" stays; "3–4M" has a second number, so it stays as typed.
          const m = v.match(/^(\d+(?:\.\d+)?)(\D*)$/);
          const value = m
            ? `<span class="ab-stat-num" data-count="${esc(m[1])}">${esc(m[1])}</span><span class="ab-stat-unit">${esc(m[2])}</span>`
            : `<span class="ab-stat-num">${esc(v)}</span>`;
          return `<li class="ab-stat"><span class="ab-stat-value">${value}</span><span class="ab-stat-label">${esc(n.label)}</span></li>`;
        })
        .join(""),

    // The pull quote sits after the second paragraph (or last, if there are fewer).
    story: (d) => {
      const ps = paragraphs(d.story);
      const quote = String(d.quote || "").trim();
      const at = Math.min(2, ps.length);
      return ps
        .map((p, i) => (i === at && quote ? pull(quote) : "") + `<p>${esc(p)}</p>`)
        .join("") + (ps.length <= at && quote ? pull(quote) : "");
    },

    journey: (d) =>
      clean(d.journey, ["year", "title", "text"])
        .map(
          (s) => `<li class="ab-step"><span class="ab-step-dot" aria-hidden="true"></span><span class="ab-step-year">${esc(s.year)}</span><div class="ab-step-body">${
            s.title ? `<h3>${esc(s.title)}</h3>` : ""
          }${s.text ? `<p>${esc(s.text)}</p>` : ""}</div></li>`
        )
        .join(""),

    work: (d) =>
      clean(d.work, ["title", "text"])
        .map(
          (w, i) => `<li class="ab-area"><span class="ab-area-num" aria-hidden="true">${BN(String(i + 1).padStart(2, "0"))}</span>${
            w.title ? `<h3>${esc(w.title)}</h3>` : ""
          }${w.text ? `<p>${esc(w.text)}</p>` : ""}</li>`
        )
        .join(""),

    /* The moving band of topics under the hero. The words are drawn twice so
       the loop is seamless; the copy is hidden from screen readers. */
    marquee: (d) => {
      const words = clean(d.work, ["title"]).map((w) => String(w.title).trim());
      if (!words.length) return "";
      // At least 8 words per run, so even one topic fills a wide screen.
      let seq = words;
      while (seq.length < 8) seq = seq.concat(words);
      const run = (hidden) =>
        `<span class="ab-band-run"${hidden ? ' aria-hidden="true"' : ""}>${seq
          .map((w, i) => `<span class="ab-band-word${i % 2 ? " is-outline" : ""}">${esc(w)}</span><span class="ab-band-sep" aria-hidden="true"></span>`)
          .join("")}</span>`;
      return run(false) + run(true);
    },

    faq: (d) =>
      clean(d.faq, ["q", "a"])
        .map(
          (f, i) => `<details class="ab-qa"${i === 0 ? " open" : ""}><summary><h3>${esc(f.q)}</h3><span class="ab-qa-icon" aria-hidden="true"></span></summary><div class="ab-qa-body">${paragraphs([f.a])
            .map((p) => `<p>${esc(p)}</p>`)
            .join("")}</div></details>`
        )
        .join(""),
  };

  // The story list also carries the pull quote, so both feed its fingerprint.
  function listSig(key, d) {
    if (key === "marquee") return sig(["m", d.work]);
    return sig(key === "story" ? [d.story, d.quote] : d[key]);
  }

  function pull(quote) {
    return `<blockquote class="ab-pull"><p>${esc(quote)}</p></blockquote>`;
  }

  // Which field decides whether a whole section shows at all: a list, or a text.
  const SECTION_FIELD = { numbers: "numbers", story: "story", journey: "journey", work: "work", marquee: "work", faq: "faq", mission: "mission" };
  function sectionEmpty(name, d) {
    const k = SECTION_FIELD[name];
    if (!k) return false;
    return LISTS[k] ? !LISTS[k](d) : !String(d[k] || "").trim();
  }

  /* ---------- structured data for search engines and AI tools ---------- */
  function isRealProfile(url) {
    // "https://instagram.com" with no account path is a placeholder, not a profile.
    try { const u = new URL(url); return /^https?:$/.test(u.protocol) && u.pathname.replace(/\/+$/, "").length > 0; } catch (e) { return false; }
  }

  function jsonLd(d, social) {
    const names = String(d.alternate_names || "").split(/[,،]/).map((s) => s.trim()).filter(Boolean);
    const sameAs = Object.keys(social || {})
      .filter((k) => !/_label$/.test(k))
      .map((k) => String(social[k] || "").trim())
      .filter(isRealProfile);
    const person = {
      "@type": "Person",
      "@id": PAGE_URL + "#person",
      name: d.name,
      url: PAGE_URL,
      description: d.seo_description || undefined,
      jobTitle: d.job_title || undefined,
      image: absUrl(d.image_url) || undefined,
      alternateName: names.length ? names : undefined,
      birthPlace: d.birth_place ? { "@type": "Place", name: d.birth_place } : undefined,
      alumniOf: d.education ? { "@type": "CollegeOrUniversity", name: d.education } : undefined,
      worksFor: d.works_for ? { "@type": "Organization", name: d.works_for } : undefined,
      knowsAbout: clean(d.work, ["title"]).map((w) => w.title),
      sameAs: sameAs.length ? sameAs : undefined,
    };
    const graph = [
      {
        "@type": "ProfilePage",
        "@id": PAGE_URL + "#page",
        url: PAGE_URL,
        name: d.seo_title || d.name,
        description: d.seo_description || undefined,
        inLanguage: "bn",
        isPartOf: { "@type": "WebSite", name: "Shahedin", url: "https://www.shahedin.com/" },
        mainEntity: { "@id": PAGE_URL + "#person" },
      },
      person,
    ];
    const faq = clean(d.faq, ["q", "a"]).filter((f) => f.q && f.a);
    if (faq.length) {
      graph.push({
        "@type": "FAQPage",
        "@id": PAGE_URL + "#faq",
        mainEntity: faq.map((f) => ({ "@type": "Question", name: f.q, acceptedAnswer: { "@type": "Answer", text: f.a } })),
      });
    }
    // "<" escaped so no saved text can close the <script> it sits in.
    return JSON.stringify({ "@context": "https://schema.org", "@graph": graph }, null, 1).replace(/</g, "\\u003c");
  }

  const api = { esc, sig, merge, safeHref, absUrl, LISTS, sectionEmpty, listSig, jsonLd, PAGE_URL };
  if (typeof module !== "undefined" && module.exports) module.exports = api;
  if (!root || !root.document) return;
  root.ShahedinAbout = api;

  /* ================= in the browser ================= */
  const doc = root.document;
  const DEFAULTS = root.SHAHEDIN_ABOUT_DEFAULTS;
  if (!DEFAULTS || !doc.querySelector("[data-about-page]")) return;

  let current = null;
  let social = null;

  function setMeta(selector, attr, value) {
    const el = doc.querySelector(selector);
    if (el && value && el.getAttribute(attr) !== value) el.setAttribute(attr, value);
  }

  function apply(d) {
    current = d;
    doc.querySelectorAll("[data-ab-text]").forEach((el) => {
      const v = String(d[el.getAttribute("data-ab-text")] || "").trim();
      if (el.textContent !== v) el.textContent = v;
      el.hidden = !v;
    });
    doc.querySelectorAll("[data-ab-href]").forEach((el) => {
      const v = safeHref(d[el.getAttribute("data-ab-href")]);
      if (v && el.getAttribute("href") !== v) el.setAttribute("href", v);
      el.hidden = !v || !el.textContent.trim(); // a button needs both a label and a safe address
    });
    doc.querySelectorAll("[data-ab-img]").forEach((el) => {
      const v = String(d[el.getAttribute("data-ab-img")] || "").trim();
      if (v && el.getAttribute("src") !== v) el.setAttribute("src", v);
      if (!el.hasAttribute("data-ab-alt")) return; // a decorative copy keeps alt=""
      const alt = String(d[el.getAttribute("data-ab-alt")] || d.name || "").trim();
      if (el.getAttribute("alt") !== alt) el.setAttribute("alt", alt);
    });
    doc.querySelectorAll("[data-ab-list]").forEach((el) => {
      const key = el.getAttribute("data-ab-list");
      const fp = listSig(key, d);
      if (el.getAttribute("data-ab-sig") === fp) return;
      el.innerHTML = LISTS[key](d);
      el.setAttribute("data-ab-sig", fp);
    });
    doc.querySelectorAll("[data-ab-section]").forEach((el) => {
      el.hidden = sectionEmpty(el.getAttribute("data-ab-section"), d);
    });

    if (d.seo_title && doc.title !== d.seo_title) doc.title = d.seo_title;
    setMeta('meta[name="description"]', "content", d.seo_description);
    setMeta('meta[property="og:title"]', "content", d.seo_title);
    setMeta('meta[property="og:description"]', "content", d.seo_description);
    setMeta('meta[property="og:image"]', "content", absUrl(d.image_url));
    writeJsonLd();
    if (!counted) zeroNumbers();
  }

  function writeJsonLd() {
    const el = doc.getElementById("ab-jsonld");
    if (!el || !current || !social) return; // until the links arrive, the baked copy stays
    const next = jsonLd(current, social);
    if (el.textContent !== next) el.textContent = next;
  }

  doc.addEventListener("sitesettings-ready", (e) => {
    social = (e.detail && e.detail.social) || null;
    writeJsonLd();
  });

  /* ---------- motion ---------- */
  const reduce = root.matchMedia && root.matchMedia("(prefers-reduced-motion: reduce)").matches;
  const numbersEl = doc.querySelector(".ab-numbers");
  let counted = reduce || !("IntersectionObserver" in root) || !numbersEl;

  /* Numbers count up the first time they come into view. The real number
     always stays in the page (search engines and screen readers read it);
     only a copy drawn on top of it, hidden from them, counts. The copy is set
     to 0 while the numbers are still below the screen, so nobody sees a drop. */
  function zeroNumbers() {
    if (counted || !numbersEl || numbersEl.getBoundingClientRect().top < root.innerHeight) return;
    numbersEl.querySelectorAll(".ab-stat-num[data-count]").forEach((el) => {
      if (el.querySelector(".ab-count")) return;
      el.classList.add("is-counting");
      el.insertAdjacentHTML("beforeend", '<span class="ab-count" aria-hidden="true">0</span>');
    });
  }
  function countUp() {
    counted = true;
    numbersEl.querySelectorAll(".ab-stat-num[data-count]").forEach((el) => {
      const copy = el.querySelector(".ab-count");
      if (!copy) return;
      const raw = el.getAttribute("data-count");
      const target = Number(raw);
      const decimals = (raw.split(".")[1] || "").length;
      const start = performance.now();
      const dur = 1600;
      (function frame(now) {
        const t = Math.min(1, (now - start) / dur);
        copy.textContent = (target * (1 - Math.pow(1 - t, 4))).toFixed(decimals);
        if (t < 1) return root.requestAnimationFrame(frame);
        copy.remove();
        el.classList.remove("is-counting");
      })(start);
    });
  }
  if (!counted) {
    zeroNumbers();
    const io = new IntersectionObserver((entries) => {
      if (!entries.some((e) => e.isIntersecting)) return;
      io.disconnect();
      countUp();
    }, { threshold: 0.35 });
    io.observe(numbersEl);
  }

  // Journey: the line fills red as you read down, and each year lights up as the line reaches it.
  const line = doc.querySelector(".ab-timeline");
  if (line) {
    let queued = false;
    const update = () => {
      queued = false;
      const r = line.getBoundingClientRect();
      const mark = root.innerHeight * 0.62;
      const p = Math.max(0, Math.min(1, (mark - r.top) / Math.max(1, r.height)));
      line.style.setProperty("--p", p.toFixed(4));
      line.querySelectorAll(".ab-step").forEach((step) => {
        step.classList.toggle("is-lit", step.getBoundingClientRect().top < mark);
      });
    };
    const ask = () => { if (!queued) { queued = true; root.requestAnimationFrame(update); } };
    root.addEventListener("scroll", ask, { passive: true });
    root.addEventListener("resize", ask);
    new MutationObserver(ask).observe(line, { childList: true });
    update();
  }

  // Last visit's saved version first, so a returning visitor sees no change at all.
  try {
    const cached = JSON.parse(root.localStorage.getItem(CACHE_KEY) || "null");
    if (cached) apply(merge(DEFAULTS, cached));
  } catch (e) { /* private mode or a broken cache: the baked page stands */ }

  (async function load() {
    try {
      if (!root.supabase || !root.SUPABASE_URL) return;
      const c = root.supabase.createClient(root.SUPABASE_URL, root.SUPABASE_ANON_KEY);
      const { data, error } = await c.from("home_content").select("value").eq("key", "about_page").maybeSingle();
      if (error) return; // keep what is showing
      const saved = data && data.value ? data.value : null;
      apply(merge(DEFAULTS, saved));
      try {
        if (saved) root.localStorage.setItem(CACHE_KEY, JSON.stringify(saved));
        else root.localStorage.removeItem(CACHE_KEY);
      } catch (e) { /* storage full or blocked */ }
    } catch (e) {
      // never break the page over its content
    }
  })();
})(typeof window !== "undefined" ? window : null);
