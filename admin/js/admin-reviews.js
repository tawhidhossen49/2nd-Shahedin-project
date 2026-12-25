(async function () {
  "use strict";
  const admin = await Admin.requireAdmin();
  if (!admin) return;

  Admin.renderShell(
    "reviews.html",
    "Reviews",
    "Reviews on course pages and store products. Approve what students wrote, or add reviews yourself.",
    admin
  );
  const content = document.getElementById("adminContent");
  content.innerHTML = `<div class="loading-row"><div class="spinner"></div> Loading reviews…</div>`;

  const c = Admin.client();

  /* Two kinds of review, one page. Course reviews come from students who
     finished the course, or from the admin (user_id empty). Product reviews
     are only ever written here. */
  const KINDS = {
    course: { table: "course_reviews", fk: "course_id", embed: "courses", label: "Course", tab: "Course reviews" },
    product: { table: "product_reviews", fk: "product_id", embed: "products", label: "Product", tab: "Product reviews" },
  };

  let kind = "course";
  let filter = "all"; // all | pending | approved
  const reviews = { course: [], product: [] };
  let courses = [];
  let products = [];

  const byAdmin = (r) => kind === "product" || !r.user_id;
  const itemTitle = (r) => {
    const e = r[KINDS[kind].embed];
    if (!e) return "(deleted)";
    return kind === "course" ? e.title_bn || e.title_en : e.name_bn || e.name_en;
  };
  const stars = (n) => "★".repeat(n) + "☆".repeat(5 - n);

  async function load() {
    const [cr, pr, cs, ps] = await Promise.all([
      c.from("course_reviews").select("*, courses(title_en, title_bn)").order("created_at", { ascending: false }),
      c.from("product_reviews").select("*, products(name_en, name_bn)").order("created_at", { ascending: false }),
      c.from("courses").select("id, title_bn, title_en, reviews_enabled").order("sort_order", { ascending: true }),
      c.from("products").select("id, name_bn, name_en").order("sort_order", { ascending: true }),
    ]);
    if (cr.error) {
      content.innerHTML = `<div class="notice">Couldn't load reviews: ${Admin.escapeHtml(cr.error.message)}</div>`;
      return false;
    }
    reviews.course = cr.data || [];
    reviews.product = pr.error ? [] : pr.data || [];
    courses = cs.data || [];
    products = ps.data || [];
    render();
    return true;
  }

  function render() {
    const all = reviews[kind];
    const filtered = all.filter((r) => (filter === "all" ? true : filter === "pending" ? !r.is_approved : r.is_approved));
    const k = KINDS[kind];
    const offCourses = kind === "course" ? courses.filter((x) => x.reviews_enabled === false) : [];

    content.innerHTML = `
      <div style="display:flex; gap:8px; margin-bottom:12px; flex-wrap:wrap; align-items:center;">
        ${Object.keys(KINDS)
          .map((key) => `<button type="button" class="btn btn-sm ${kind === key ? "btn-primary" : "btn-ghost"}" data-kind="${key}">${KINDS[key].tab} (${reviews[key].length})</button>`)
          .join("")}
        <span style="flex:1"></span>
        <button type="button" class="btn btn-primary btn-sm" id="addReviewBtn">+ Add review</button>
      </div>
      <div class="filter-tabs" style="display:flex; gap:8px; margin-bottom:16px;">
        <button type="button" class="btn btn-sm ${filter === "all" ? "btn-primary" : "btn-ghost"}" data-filter="all">All (${all.length})</button>
        <button type="button" class="btn btn-sm ${filter === "pending" ? "btn-primary" : "btn-ghost"}" data-filter="pending">Pending (${all.filter((r) => !r.is_approved).length})</button>
        <button type="button" class="btn btn-sm ${filter === "approved" ? "btn-primary" : "btn-ghost"}" data-filter="approved">Approved (${all.filter((r) => r.is_approved).length})</button>
      </div>
      ${
        offCourses.length
          ? `<div class="notice" style="margin-bottom:16px;">Reviews are switched off on: ${offCourses
              .map((x) => `<strong>${Admin.escapeHtml(x.title_bn || x.title_en)}</strong>`)
              .join(", ")}. Their reviews stay hidden until you turn on <em>Reviews section</em> for that course in Courses.</div>`
          : ""
      }
      ${
        !filtered.length
          ? `<div class="notice">No reviews here yet.</div>`
          : `<table class="admin-table">
        <thead><tr><th>${k.label}</th><th>Name</th><th>Rating</th><th>Review</th><th>Status</th><th>Date</th><th></th></tr></thead>
        <tbody>
          ${filtered
            .map((r) => {
              const date = new Date(r.created_at).toLocaleDateString();
              return `<tr data-id="${Admin.escapeHtml(r.id)}">
                <td>${Admin.escapeHtml(itemTitle(r))}</td>
                <td>${Admin.escapeHtml(r.student_name)}<div class="row-sub">${byAdmin(r) ? "Added by admin" : "Student"}</div></td>
                <td>${stars(r.rating)}</td>
                <td style="max-width:320px;"><span class="row-sub">${Admin.escapeHtml(r.review_text)}</span></td>
                <td>${r.is_approved ? '<span class="badge badge-live">Approved</span>' : '<span class="badge badge-draft">Pending</span>'}</td>
                <td class="row-sub">${date}</td>
                <td class="row-actions">
                  ${byAdmin(r) ? `<button type="button" class="btn btn-ghost btn-sm" data-edit="${Admin.escapeHtml(r.id)}">Edit</button>` : ""}
                  <button type="button" class="btn btn-ghost btn-sm" data-toggle="${Admin.escapeHtml(r.id)}">${r.is_approved ? "Unpublish" : "Approve"}</button>
                  <button type="button" class="btn btn-danger btn-sm" data-delete="${Admin.escapeHtml(r.id)}"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M4 7h16M9 7V4h6v3m-8 0 1 13h8l1-13"/></svg>Delete</button>
                </td>
              </tr>`;
            })
            .join("")}
        </tbody>
      </table>`
      }`;

    content.querySelectorAll("[data-kind]").forEach((btn) =>
      btn.addEventListener("click", () => {
        kind = btn.dataset.kind;
        filter = "all";
        render();
      })
    );
    content.querySelectorAll("[data-filter]").forEach((btn) =>
      btn.addEventListener("click", () => {
        filter = btn.dataset.filter;
        render();
      })
    );
    content.querySelector("#addReviewBtn").addEventListener("click", () => openModal(null));
    content.querySelectorAll("[data-edit]").forEach((btn) => btn.addEventListener("click", () => openModal(btn.dataset.edit)));
    content.querySelectorAll("[data-toggle]").forEach((btn) => btn.addEventListener("click", () => toggleApproval(btn.dataset.toggle, btn)));
    content.querySelectorAll("[data-delete]").forEach((btn) => btn.addEventListener("click", () => deleteReview(btn.dataset.delete)));
  }

  async function toggleApproval(id, btn) {
    const review = reviews[kind].find((r) => r.id === id);
    if (!review) return;
    btn.disabled = true;
    const { error } = await c.from(KINDS[kind].table).update({ is_approved: !review.is_approved }).eq("id", id);
    btn.disabled = false;
    if (error) {
      Admin.toast("Couldn't update: " + error.message, true);
      return;
    }
    review.is_approved = !review.is_approved;
    Admin.toast(review.is_approved ? "Review published." : "Review unpublished.");
    render();
  }

  async function deleteReview(id) {
    if (!confirm("Delete this review? This can't be undone.")) return;
    const { error } = await c.from(KINDS[kind].table).delete().eq("id", id);
    if (error) {
      Admin.toast("Couldn't delete: " + error.message, true);
      return;
    }
    reviews[kind] = reviews[kind].filter((r) => r.id !== id);
    Admin.toast("Review deleted.");
    render();
  }

  /* Add (id null) or edit a review the admin wrote. Students' own reviews are
     never edited here: their words stay theirs. */
  function openModal(id) {
    const v = id ? reviews[kind].find((r) => r.id === id) : null;
    if (v && !byAdmin(v)) return;
    const k = KINDS[kind];
    const items = kind === "course" ? courses : products;
    const name = (x) => (kind === "course" ? x.title_bn || x.title_en : x.name_bn || x.name_en);

    const backdrop = document.createElement("div");
    backdrop.className = "modal-backdrop";
    backdrop.innerHTML = `
      <div class="modal" style="max-width:560px;">
        <div class="modal-head">
          <h2>${v ? "Edit review" : `Add a ${k.label.toLowerCase()} review`}</h2>
          <button class="modal-close" id="closeModal" aria-label="Close">&times;</button>
        </div>
        <form id="reviewForm" novalidate>
          <div class="form-grid">
            <div class="form-field full">
              <label for="f_item">${k.label}</label>
              <select id="f_item" required>
                <option value="">Choose…</option>
                ${items
                  .map((x) => `<option value="${Admin.escapeHtml(x.id)}" ${v && v[k.fk] === x.id ? "selected" : ""}>${Admin.escapeHtml(name(x))}</option>`)
                  .join("")}
              </select>
              <span class="hint" id="itemHint"></span>
            </div>
            <div class="form-field">
              <label for="f_name">Name <span class="hint">shown on the review</span></label>
              <input type="text" id="f_name" maxlength="80" required value="${Admin.escapeHtml(v?.student_name || "")}">
            </div>
            <div class="form-field">
              <label for="f_rating">Rating</label>
              <select id="f_rating">
                ${[5, 4, 3, 2, 1].map((n) => `<option value="${n}" ${(v?.rating ?? 5) === n ? "selected" : ""}>${stars(n)} (${n})</option>`).join("")}
              </select>
            </div>
            <div class="form-field full">
              <label for="f_text">Review</label>
              <textarea id="f_text" rows="5" maxlength="2000" required>${Admin.escapeHtml(v?.review_text || "")}</textarea>
            </div>
            <div class="form-field full">
              <label class="form-check"><input type="checkbox" id="f_approved" ${v ? (v.is_approved ? "checked" : "") : "checked"}> Show on the site now</label>
            </div>
          </div>
          <div class="modal-foot">
            <button type="button" class="btn btn-ghost" id="cancelBtn">Cancel</button>
            <button type="submit" class="btn btn-primary">${v ? "Save changes" : "Add review"}</button>
          </div>
        </form>
      </div>`;
    document.body.appendChild(backdrop);

    const close = () => backdrop.remove();
    backdrop.querySelector("#closeModal").addEventListener("click", close);
    backdrop.querySelector("#cancelBtn").addEventListener("click", close);
    backdrop.addEventListener("click", (e) => {
      if (e.target === backdrop) close();
    });

    const itemEl = backdrop.querySelector("#f_item");
    const hintEl = backdrop.querySelector("#itemHint");
    const syncHint = () => {
      const course = kind === "course" ? courses.find((x) => x.id === itemEl.value) : null;
      hintEl.textContent =
        course && course.reviews_enabled === false
          ? "Reviews are switched off for this course. Turn on “Reviews section” in Courses to show them."
          : "";
    };
    itemEl.addEventListener("change", syncHint);
    syncHint();

    backdrop.querySelector("#reviewForm").addEventListener("submit", async (e) => {
      e.preventDefault();
      const btn = e.submitter || backdrop.querySelector("button[type=submit]");
      const nameEl = backdrop.querySelector("#f_name");
      const textEl = backdrop.querySelector("#f_text");
      Admin.clearFieldErrors(backdrop);
      let bad = false;
      if (!itemEl.value) { Admin.showFieldError(itemEl, `Choose a ${k.label.toLowerCase()}.`); bad = true; }
      if (!nameEl.value.trim()) { Admin.showFieldError(nameEl, "Enter a name."); bad = true; }
      if (!textEl.value.trim()) { Admin.showFieldError(textEl, "Write the review."); bad = true; }
      if (bad) return;

      const payload = {
        [k.fk]: itemEl.value,
        student_name: nameEl.value.trim(),
        rating: parseInt(backdrop.querySelector("#f_rating").value, 10),
        review_text: textEl.value.trim(),
        is_approved: backdrop.querySelector("#f_approved").checked,
      };
      if (kind === "course" && !v) payload.user_id = null; // written by the admin, not a student account

      btn.disabled = true;
      const original = btn.textContent;
      btn.textContent = "Saving…";
      const { error } = v
        ? await c.from(k.table).update(payload).eq("id", v.id)
        : await c.from(k.table).insert(payload);
      btn.disabled = false;
      btn.textContent = original;
      if (error) {
        Admin.toast("Couldn't save: " + error.message, true);
        return;
      }
      Admin.toast(v ? "Review updated." : "Review added.");
      close();
      await load();
    });
  }

  await load();
})();
