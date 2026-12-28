/* Admin -> About page (admin/about.html).
   Edits the public About page (/about). Everything is saved together as one
   home_content row, key "about_page", in the same shape as
   js/about-defaults.js. Anything never saved shows the default text. */
(async function () {
  "use strict";
  const admin = await Admin.requireAdmin();
  if (!admin) return;

  Admin.renderShell(
    "about.html",
    "About page",
    "Everything on the About page. Google and AI tools read this page to learn who Shahedin is, so keep it true and complete. Changes go live as soon as you save.",
    admin
  );
  const content = document.getElementById("adminContent");
  const DEFAULTS = window.SHAHEDIN_ABOUT_DEFAULTS;
  const About = window.ShahedinAbout;
  if (!DEFAULTS || !About) {
    content.innerHTML = `<div class="notice">The About page files didn't load. Refresh the page.</div>`;
    return;
  }
  content.innerHTML = `<div class="loading-row"><div class="spinner"></div> Loading the About page…</div>`;

  const c = Admin.client();
  const { data, error } = await c.from("home_content").select("value").eq("key", "about_page").maybeSingle();
  if (error) {
    content.innerHTML = `<div class="notice">Couldn't load the About page: ${Admin.escapeHtml(error.message)}</div>`;
    return;
  }
  let saved = About.merge(DEFAULTS, data && data.value);
  const esc = Admin.escapeHtml;

  /* ---------- building blocks ---------- */
  function field(key, label, opts) {
    opts = opts || {};
    const val = saved[key] || "";
    const ph = opts.placeholder ? ` placeholder="${esc(opts.placeholder)}"` : "";
    const max = opts.count ? ` data-count="${opts.count}"` : "";
    const input = opts.textarea
      ? `<textarea id="ab_${key}" data-k="${key}" rows="${opts.rows || 3}"${ph}${max}>${esc(val)}</textarea>`
      : `<input type="text" id="ab_${key}" data-k="${key}" value="${esc(val)}"${ph}${max}>`;
    const hint = opts.hint ? ` <span class="hint">${esc(opts.hint)}</span>` : "";
    const counter = opts.count ? `<span class="hint ab-count" data-count-for="${key}"></span>` : "";
    return `<div class="form-field${opts.full ? " full" : ""}"><label for="ab_${key}">${label}${hint}</label>${input}${counter}</div>`;
  }

  /* Repeatable lists. Each item is a card with its own inputs, plus buttons to
     move it up or down (order matters: the journey reads top to bottom). */
  const LISTS = {
    facts: { add: "+ Add a fact", fields: [{ k: "label", label: "Label, e.g. পড়াশোনা" }, { k: "value", label: "Value, e.g. ঢাকা বিশ্ববিদ্যালয়" }], row: true },
    numbers: { add: "+ Add a number", fields: [{ k: "value", label: "Number, e.g. 950K+" }, { k: "label", label: "What it counts, e.g. মোট ভিউ" }], row: true },
    story: { add: "+ Add a paragraph", plain: true, label: "Paragraph" },
    journey: { add: "+ Add a year", fields: [{ k: "year", label: "Year, e.g. ২০২০" }, { k: "title", label: "Title, e.g. প্রথম ভিডিও" }, { k: "text", label: "One or two sentences", area: true }] },
    work: { add: "+ Add a topic", fields: [{ k: "title", label: "Topic, e.g. ভূরাজনীতি" }, { k: "text", label: "One sentence about it", area: true }] },
    faq: { add: "+ Add a question", fields: [{ k: "q", label: "Question, e.g. শাহেদীন কে?" }, { k: "a", label: "Answer, written as a full sentence", area: true }] },
  };

  function listBlock(key, label, hint) {
    return `<div class="ab-list-block">
      <div class="ab-list-label">${label}${hint ? ` <span class="hint">${esc(hint)}</span>` : ""}</div>
      <div class="ab-list" data-list="${key}"></div>
      <button type="button" class="btn btn-ghost btn-sm" data-add="${key}">${LISTS[key].add}</button>
    </div>`;
  }

  const ARROW_UP = `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 19V5M5 12l7-7 7 7"/></svg>`;
  const ARROW_DOWN = `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 5v14M19 12l-7 7-7-7"/></svg>`;
  const CROSS = `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>`;

  function addItem(key, value) {
    const spec = LISTS[key];
    const wrap = content.querySelector(`[data-list="${key}"]`);
    const el = document.createElement("div");
    el.className = "module-block ab-item";
    const inputs = spec.plain
      ? `<textarea data-f="value" rows="5" aria-label="${spec.label}" placeholder="${spec.label}">${esc(value || "")}</textarea>`
      : spec.fields
          .map((f) => {
            const v = value ? value[f.k] || "" : "";
            return f.area
              ? `<textarea data-f="${f.k}" rows="2" aria-label="${esc(f.label)}" placeholder="${esc(f.label)}">${esc(v)}</textarea>`
              : `<input type="text" data-f="${f.k}" aria-label="${esc(f.label)}" placeholder="${esc(f.label)}" value="${esc(v)}">`;
          })
          .join("");
    el.innerHTML = `<div class="ab-item-fields${spec.row ? " is-row" : ""}">${inputs}</div>
      <div class="ab-item-tools">
        <button type="button" class="icon-btn" data-move="-1" title="Move up" aria-label="Move up">${ARROW_UP}</button>
        <button type="button" class="icon-btn" data-move="1" title="Move down" aria-label="Move down">${ARROW_DOWN}</button>
        <button type="button" class="icon-btn remove-item" title="Remove" aria-label="Remove">${CROSS}</button>
      </div>`;
    wrap.appendChild(el);
    return el;
  }

  function collect(key) {
    const spec = LISTS[key];
    const items = Array.from(content.querySelectorAll(`[data-list="${key}"] > .ab-item`));
    if (spec.plain) return items.map((el) => el.querySelector('[data-f="value"]').value.trim()).filter(Boolean);
    return items
      .map((el) => {
        const o = {};
        spec.fields.forEach((f) => { o[f.k] = el.querySelector(`[data-f="${f.k}"]`).value.trim(); });
        return o;
      })
      .filter((o) => Object.values(o).some(Boolean));
  }

  // A photo: the current one, a file picker, and the fields that describe it.
  function photoBlock(key, label, hint, extra) {
    return `<div class="ab-photo">
      <img class="ab-photo-preview" data-preview="${key}" src="${esc(saved[key])}" alt="">
      <div class="ab-photo-fields">
        <div class="form-field">
          <label for="ab_file_${key}">${label} <span class="hint">${esc(hint)}</span></label>
          <input type="file" id="ab_file_${key}" data-photo="${key}" accept="image/*">
        </div>
        ${extra}
      </div>
    </div>`;
  }

  const saveBtn = `<button type="submit" class="btn btn-primary btn-sm">Save</button>`;
  function panel(title, desc, body) {
    return `<section class="panel">
      <div class="panel-head"><div><h2>${title}</h2>${desc ? `<p>${desc}</p>` : ""}</div>${saveBtn}</div>
      ${body}
    </section>`;
  }

  /* ---------- the page ---------- */
  content.innerHTML = `
    <div class="ab-toolbar">
      <p>Every Save button saves the whole page. A section you empty completely is hidden on the site.</p>
      <a class="btn btn-ghost btn-sm" href="/about" target="_blank" rel="noopener">Open the About page ↗</a>
    </div>
    <form id="aboutForm" novalidate>
      ${panel("Top of the page", "Name, one-line role, short introduction, photo and the two buttons.", `
        <div class="form-grid">
          ${field("name", "Name", { placeholder: "শাহেদীন" })}
          ${field("role", "Role (one line under the name)", { placeholder: "কনটেন্ট ক্রিয়েটর, ভূরাজনীতি বিশ্লেষক ও শিক্ষক" })}
          ${field("intro", "Short introduction", { textarea: true, full: true, rows: 3, hint: "two or three sentences" })}
        </div>
        ${photoBlock("image_url", "Main photo", "a tall photo on a dark background looks best; its edges fade into the page. Leave empty to keep the current one.",
          field("image_alt", "Photo description", { hint: "read aloud to blind visitors and used by Google Images", placeholder: "শাহেদীনের প্রতিকৃতি" }))}
        ${listBlock("facts", "Quick facts", "shown under the introduction, best with 4")}
        <div class="form-grid">
          ${field("cta1_label", "Button 1 text", { placeholder: "কোর্সগুলো দেখুন" })}
          ${field("cta1_href", "Button 1 link", { placeholder: "/courses", hint: "a page like /courses, or a full https:// address" })}
          ${field("cta2_label", "Button 2 text", { placeholder: "যোগাযোগ করুন" })}
          ${field("cta2_href", "Button 2 link", { placeholder: "/contact" })}
        </div>`)}

      ${panel("Numbers", "The strip of big numbers under the top section.", listBlock("numbers", "Numbers", "best with 4. Remove them all to hide the strip"))}

      ${panel("Story", "The life story, in Shahedin's own words, beside a second photo.", `
        ${field("story_title", "Heading", { full: true })}
        ${photoBlock("story_image_url", "Story photo", "upright (4:5). Leave empty to keep the current one.",
          field("story_image_alt", "Photo description", { placeholder: "ক্যামেরার সামনে কথা বলছেন শাহেদীন" }) +
          field("story_image_caption", "Caption under the photo", { hint: "optional" }))}
        ${listBlock("story", "Paragraphs")}
        ${field("quote", "Highlighted quote", { textarea: true, full: true, rows: 2, hint: "shown large after the second paragraph. No quotation marks needed, the page adds them. Leave empty for none" })}`)}

      ${panel("Journey", "One line per year, oldest first. The last one is highlighted in red.", `
        ${field("journey_title", "Heading", { full: true })}
        ${listBlock("journey", "Years")}`)}

      ${panel("Latest videos", "His 3 newest YouTube videos appear here by themselves.", `
        ${field("videos_title", "Heading", { full: true })}`)}

      ${panel("What he works on", "These topics also scroll across the band under the top section.", `
        <div class="form-grid">
          ${field("work_title", "Heading")}
          ${field("work_intro", "Line beside the heading", { textarea: true, rows: 2 })}
        </div>
        ${listBlock("work", "Topics", "best with 4. These are also given to Google as what he is an expert in")}`)}

      ${panel("Mission", "The large centred statement. Leave empty to hide it.", `
        ${field("mission", "Statement", { textarea: true, full: true, rows: 3, hint: "no quotation marks needed" })}
        ${field("mission_by", "Signed by", { placeholder: "শাহেদীন" })}`)}

      ${panel("Questions and answers", "Google and AI tools often answer searches straight from these. Write full, true sentences.", `
        ${field("faq_title", "Heading", { full: true })}
        ${listBlock("faq", "Questions", "the first one shows open")}`)}

      ${panel("Closing box", `The box at the bottom with the YouTube, Facebook and email buttons. Those links come from <a href="/admin/settings">Contact &amp; social links</a>.`, `
        <div class="form-grid">
          ${field("connect_title", "Heading")}
          ${field("connect_text", "Line under the heading", { textarea: true, rows: 2 })}
        </div>`)}

      ${panel("Google and AI tools", "Not shown on the page itself. This is what search results show, and the facts given to Google and AI tools about who Shahedin is.", `
        <div class="form-grid">
          ${field("seo_title", "Title in Google results", { full: true, count: 60 })}
          ${field("seo_description", "Description in Google results", { textarea: true, full: true, rows: 3, count: 160 })}
          ${field("alternate_names", "Other names people search for", { full: true, hint: "separate with commas, in Bangla and English" })}
          ${field("job_title", "Job title")}
          ${field("birth_place", "Home town")}
          ${field("education", "University")}
          ${field("works_for", "Works at")}
        </div>`)}
    </form>`;

  const form = content.querySelector("#aboutForm");

  function fill(d) {
    Object.keys(LISTS).forEach((key) => {
      content.querySelector(`[data-list="${key}"]`).innerHTML = "";
      (d[key] || []).forEach((item) => addItem(key, item));
    });
  }
  fill(saved);

  // A card's ↑ ↓ ✕ buttons, and the "+ Add" buttons.
  content.addEventListener("click", (e) => {
    const add = e.target.closest("[data-add]");
    if (add) {
      const el = addItem(add.dataset.add);
      el.querySelector("input,textarea").focus();
      dirty = true;
      return;
    }
    const item = e.target.closest(".ab-item");
    if (!item) return;
    if (e.target.closest(".remove-item")) { item.remove(); dirty = true; return; }
    const move = e.target.closest("[data-move]");
    if (move) {
      const sib = move.dataset.move === "-1" ? item.previousElementSibling : item.nextElementSibling;
      if (!sib) return;
      if (move.dataset.move === "-1") sib.before(item); else sib.after(item);
      move.focus();
      dirty = true;
    }
  });

  // Live character counts for the two Google fields.
  function updateCount(input) {
    const out = content.querySelector(`[data-count-for="${input.dataset.k}"]`);
    if (!out) return;
    const n = [...input.value.trim()].length;
    const max = Number(input.dataset.count);
    out.textContent = n > max ? `${n} characters — Google may cut it after about ${max}` : `${n} of about ${max} characters`;
    out.classList.toggle("is-over", n > max);
  }
  content.querySelectorAll("[data-count]").forEach(updateCount);

  // New photo chosen: show it straight away; it uploads on Save.
  const photos = Array.from(content.querySelectorAll("[data-photo]"));
  const previewUrls = {};
  photos.forEach((input) => {
    const key = input.dataset.photo;
    input.addEventListener("change", () => {
      if (previewUrls[key]) URL.revokeObjectURL(previewUrls[key]);
      const f = input.files[0];
      previewUrls[key] = f ? URL.createObjectURL(f) : null;
      content.querySelector(`[data-preview="${key}"]`).src = previewUrls[key] || saved[key];
    });
  });

  let dirty = false;
  form.addEventListener("input", (e) => {
    dirty = true;
    if (e.target.dataset && e.target.dataset.count) updateCount(e.target);
  });
  form.addEventListener("change", () => { dirty = true; });
  window.addEventListener("beforeunload", (e) => {
    if (!dirty) return;
    e.preventDefault();
    e.returnValue = "";
  });

  /* ---------- save ---------- */
  function validate(value) {
    Admin.clearFieldErrors(form);
    const bad = [];
    if (!value.name) bad.push([content.querySelector("#ab_name"), "The page needs a name."]);
    [["cta1_label", "cta1_href"], ["cta2_label", "cta2_href"]].forEach(([label, href]) => {
      if (!value[label] && !value[href]) return; // both empty: the button is simply hidden
      if (!value[label]) bad.push([content.querySelector("#ab_" + label), "Add the button text, or clear the link to hide this button."]);
      if (!About.safeHref(value[href]))
        bad.push([content.querySelector("#ab_" + href), "Use a page on this site like /courses, or a full address starting with https://"]);
    });
    bad.forEach(([el, msg]) => Admin.showFieldError(el, msg));
    if (bad.length) {
      bad[0][0].focus();
      bad[0][0].scrollIntoView({ block: "center", behavior: "smooth" });
    }
    return !bad.length;
  }

  let saving = false;
  form.addEventListener("submit", async (e) => {
    e.preventDefault();
    if (saving) return;
    const value = {};
    Object.keys(DEFAULTS).forEach((k) => {
      if (LISTS[k]) value[k] = collect(k);
    });
    content.querySelectorAll("[data-k]").forEach((el) => { value[el.dataset.k] = el.value.trim(); });
    photos.forEach((input) => { value[input.dataset.photo] = saved[input.dataset.photo]; });
    if (!validate(value)) { Admin.toast("Please fix the highlighted fields.", true); return; }

    const buttons = Array.from(form.querySelectorAll('button[type="submit"]'));
    saving = true;
    buttons.forEach((b) => { b.disabled = true; b.textContent = "Saving…"; });
    try {
      for (const input of photos) {
        if (input.files[0]) value[input.dataset.photo] = await Admin.uploadImage(input.files[0], "home");
      }
      const { error: err } = await c.from("home_content").upsert({ key: "about_page", value });
      if (err) throw err;
      saved = About.merge(DEFAULTS, value);
      photos.forEach((input) => { input.value = ""; });
      dirty = false;
      Admin.toast("Saved. The About page shows it now.");
    } catch (err) {
      Admin.toast("Couldn't save: " + (err.message || err), true);
    } finally {
      saving = false;
      buttons.forEach((b) => { b.disabled = false; b.textContent = "Save"; });
    }
  });
})();
