const $ = (s) => document.querySelector(s);
const app = $("#app"),
  modal = $("dialog");
const esc = (v) =>
  String(v ?? "").replace(
    /[&<>"']/g,
    (c) =>
      ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[
        c
      ],
  );
const names = {
  dashboard: "Dashboard",
  products: "Products",
  inventory: "Inventory",
  orders: "Orders",
  marketplaces: "Marketplaces",
  shipments: "Shipments",
  imports: "Imports",
  jobs: "Background Jobs",
  "audit-logs": "Audit Log",
  settings: "Settings",
  movements: "Inventory movements",
  sync: "Sync history",
};
const paths = [
  "M3 3h7v7H3z M14 3h7v7h-7z M3 14h7v7H3z M14 14h7v7h-7z",
  "M3 7l9-5 9 5v10l-9 5-9-5z M3 7l9 5 9-5 M12 12v10 M8 4l9 5",
  "M2 21V8l10-6 10 6v13H2 M6 21V10h12v11 M6 14h12 M6 18h12",
  "M2 3h3l3 13h11l3-9H6 M10 20a1 1 0 1 1-2 0 1 1 0 1 1 2 0 M20 20a1 1 0 1 1-2 0 1 1 0 1 1 2 0",
  "M4 11v10h16V11 M2 9l3-6h14l3 6q-2 5-5 1-3 4-5 0-3 4-5 0-3 4-5-1 M9 21v-6h6v6",
  "M3 17H2V5h13v12H9 M15 9h4l3 5v3h-2 M9 18a3 3 0 1 1-6 0 3 3 0 1 1 6 0 M20 18a3 3 0 1 1-6 0 3 3 0 1 1 6 0",
  "M12 16V3l-5 5 M12 3l5 5 M3 15v6h18v-6",
  "M3 11a9 9 0 0 1 15-6l3 3 M21 3v5h-5 M21 13a9 9 0 0 1-15 6l-3-3 M3 21v-5h5",
  "M5 3h14v18H5z M9 8h6 M9 12h6 M9 16h4",
  "M3 6h6m4 0h8 M3 12h11m4 0h3 M3 18h3m4 0h11 M9 4h4v4H9z M14 10h4v4h-4z M6 16h4v4H6z",
  "M3 7l9-5 9 5-9 5z M3 12l9 5 9-5 M3 17l9 5 9-5",
  "M10 4H4v16h6 M9 12h12l-5-5 M21 12l-5 5",
  "M3 6h18 M3 12h18 M3 18h18",
  "M12 2v20 M17 6h-7a3 3 0 0 0 0 6h4a3 3 0 0 1 0 6H7",
];
const icon = (i) =>
  `<svg viewBox="0 0 24 24" aria-hidden="true"><path d="${paths[i]}"/></svg>`;
const brand = `<div class="brand">${icon(10)} StockBridge</div>`;
let csrf,
  user,
  warehouses,
  page,
  params,
  rows,
  timer,
  version = 0;
const canEdit = () => ["admin", "manager"].includes(user.role);
const accessLabel = () =>
  user.role === "admin" ? "Administrator" : canEdit() ? "Inventory manager" : "Viewer · Read only";
const accessSummary = () =>
  !canEdit()
    ? "Read-only access to records, costs, audit history and CSV error reports."
    : "Manage products, stock, orders, shipments, imports, marketplace syncs and personal API tokens. " +
      (user.role === "admin" ? "You can retry failed jobs." : "Only administrators can retry failed jobs.");

// Browser tabs share the session cookie. Never leave another account's controls on screen.
const sessions = window.BroadcastChannel ? new BroadcastChannel("stockbridge-session") : null;
if (sessions) sessions.onmessage = () => location.reload();
async function api(
  path,
  body,
  method = body ? "POST" : "GET",
  key = crypto.randomUUID(),
) {
  const headers = { "X-CSRF-Token": csrf || "", "Idempotency-Key": key };
  if (body && !(body instanceof FormData)) {
    headers["Content-Type"] = "application/json";
    body = JSON.stringify(body);
  }
  const response = await fetch("/ui/" + path, { method, headers, body });
  const result = await response.json();
  if (!response.ok) {
    if (response.status === 401 && user) location.reload();
    throw Object.assign(Error(result.error.message), { field: result.error.field, status: response.status });
  }
  return result.data;
}
function notify(msg) {
  const el = $("#notice");
  el.textContent = msg;
  el.hidden = false;
  clearTimeout(timer);
  timer = setTimeout(() => (el.hidden = true), 4000);
}
const badge = (s) =>
  `<span class="badge ${esc(s)}">${esc(String(s).replaceAll("_", " "))}</span>`;
const btn = (text, action, cl = "primary") =>
  `<button type="button" class="${cl}" data-act="${action}">${text}</button>`;
const link = (path, label) => `<a href="#${path}">${label}</a>`;
const number = (n) => Number(n).toLocaleString("en-US");
const money = (n) => "$" + String(n).replace(/\B(?=(\d{3})+(?!\d))/g, ",");
const columns = {
  products: "sku name grade category price active",
  inventory: "sku name warehouse on_hand reserved available",
  orders: "id customer channel created_at total status",
  marketplaces: "id name",
  shipments: "order_id tracking status",
  jobs: "id type argument status attempts due error",
  "audit-logs": "id actor action reference created_at",
  imports: "id dry_run status accepted rejected created_at",
  sync: "account_id status detail created_at",
  movements:
    "id product_id warehouse_id operation physical_delta held_delta reference actor reason created_at",
};
const labels = {
  grade: "Condition",
  active: "Status",
  id: "ID",
  sku: "SKU",
  created_at: "Date · UTC",
  account_id: "Market",
  dry_run: "Mode",
};
function table(type, data, sorts = []) {
  if (!data.length) return '<p class="pad">No records found.</p>';
  const fields = (
    sorts.length
      ? columns[type]
      : type === "orders"
        ? "id customer total status"
        : "account_id status created_at"
  ).split(" ");
  const extra =
    type === "imports" ||
    (type === "marketplaces" && canEdit()) ||
    (type === "jobs" && user.role === "admin");
  const head = fields
    .map((k) => {
      const label = labels[k] || k.replaceAll("_", " ");
      return `<th>${sorts.includes(k) ? btn(label + (params.sort === k ? (params.dir === "asc" ? " ↑" : " ↓") : " ↕"), "sort:" + k, "") : label}</th>`;
    })
    .join("");
  const body = data
    .map((r) => {
      const cells = fields
        .map((k) => {
          const v = r[k];
          let html = esc(v ?? "—");
          if (k === "status" || k === "active")
            html = badge(k === "status" ? v : v ? "active" : "inactive");
          if (k === "price" || k === "total") html = money(v);
          if (k === "sku")
            html = btn(esc(v), "product:" + (r.product_id || r.id), "link");
          if (k === "account_id") html = v === 1 ? "DemoMarket" : "TradeHub";
          if (k === "dry_run") html = v ? "Dry run" : "Apply";
          if ((type === "orders" && k === "id") || k === "order_id")
            html = btn("SB-" + v, "order:" + v, "link");
          return `<td title="${esc(v)}">${html}</td>`;
        })
        .join("");
      const action =
        type === "imports"
          ? `<a href="/ui/imports/${r.id}/errors">Error CSV</a>`
          : type === "marketplaces"
            ? btn("Pull orders", "marketplaces/" + r.id + "/sync", "") +
              " " +
              btn("Push stock", "marketplaces/" + r.id + "/stock", "")
            : r.status === "failed"
              ? btn("Retry", "jobs/" + r.id + "/retry", "link")
              : "";
      return `<tr>${cells}${extra ? "<td>" + action + "</td>" : ""}</tr>`;
    })
    .join("");
  return `<div class="scroll"><table><thead><tr>${head}${extra ? "<th>Actions</th>" : ""}</tr></thead><tbody>${body}</tbody></table></div>`;
}
function chart(data) {
  const max = Math.max(1, ...data.flatMap((r) => [+r.inbound, +r.outbound]));
  const unit = Math.ceil(max / 4);
  const step = 548 / Math.max(data.length, 1);
  return `<svg class="chart" viewBox="0 0 600 218" role="img" aria-label="Daily stock received and removed">${[0, 1, 2, 3, 4].map((n) => `<text x="0" y="${182 - n * 40}">${unit * n}</text><path stroke="#e6ebf2" d="M42 ${178 - n * 40}h548"/>`).join("")}${data
    .map((r, i) => {
      const x = 42 + step * (i + 0.5);
      return (
        ["inbound", "outbound"]
          .map((k, j) => {
            const h = (r[k] * 40) / unit;
            return `<rect x="${x - 12 + j * 13}" y="${178 - h}" width="11" height="${h}" rx="3" fill="${j ? "#0aa784" : "#2871ed"}"><title>${r.day} · ${r[k]} ${k}</title></rect>`;
          })
          .join("") +
        `<text text-anchor="middle" x="${x}" y="202">${r.day.slice(5).replace("-", "/")}</text>`
      );
    })
    .join("")}</svg>`;
}
const panel = (title, target, content, tail = "") =>
  `<article class="panel"><div class="row"><h2>${title}</h2>${tail || link(target, "View all →")}</div>${content}</article>`;
function dashboard(d) {
  const m = d.metrics;
  return `<div class="metrics">${[
    ["Active products", number(m.products), 1],
    ["Available units", number(m.available), 2],
    ["Reserved units", number(m.reserved), 3],
    ["Inventory value", money(m.valuation), 13],
  ]
    .map(
      ([l, v, i]) =>
        `<article><div class="title"><span class="symbol">${icon(i)}</span>${l}</div><strong>${v}</strong></article>`,
    )
    .join("")}</div>
 <div class="summary">${link("orders?status=pending", `Pending orders <b>${m.pending}</b>`)}${link("jobs?status=failed&scope=sync", `Failed sync jobs <b>${m.failures}</b>`)}</div>
 <div class="split">${panel("Inventory movement", "movements", chart(d.chart), '<div class="legend"><span>Inbound</span><span>Outbound</span> · 14 days</div>')}
 ${panel("Low stock · " + m.low, "products?scope=low", d.low.map((r) => `<div class="row alert"><div>${esc(r.sku)}<small>${esc(r.name)}</small></div><span class="badge low">${r.available} left</span></div>`).join("") || '<p class="pad">No alerts</p>')}</div>
 <div class="split">${panel("Recent orders", "orders", table("orders", d.orders))}${panel("Sync activity", "sync", table("sync", d.sync))}</div>`;
}
function shell() {
  app.innerHTML = `<aside>${brand}<nav>${Object.entries(names)
    .slice(0, 10)
    .map(
      ([k, v], i) =>
        `${i === 1 ? "<small>OPERATIONS</small>" : i === 6 ? "<small>MANAGEMENT</small>" : ""}<a href="#${k}">${icon(i)}${v}</a>`,
    )
    .join(
      "",
    )}</nav><div class="profile"><span class="avatar">${esc(user.login[0].toUpperCase())}</span><div>${esc(user.login)}<small>${esc(user.role)}</small></div><button title="Sign out" data-act="logout">${icon(11)}</button></div></aside>
 <main><div class="bar"><div class="title"><button id="menu" aria-label="Menu" data-act="menu">${icon(12)}</button><span class="muted">Workspace &nbsp; /</span><b></b></div><a class="live" href="#settings" title="View permissions">${accessLabel()}</a></div><section></section></main>`;
  render();
}
function select(name, options, value = "") {
  return `<select name="${name}" aria-label="${name}">${options.map(([key, text]) => `<option value="${esc(key)}" ${String(key) === String(value) ? "selected" : ""}>${esc(text)}</option>`).join("")}</select>`;
}
function filter() {
  if (page === "products")
    return select(
      "active",
      [
        ["", "All statuses"],
        [1, "Active"],
        [0, "Inactive"],
      ],
      params.active,
    );
  if (page === "inventory")
    return select(
      "warehouse",
      [["", "All warehouses"], ...warehouses.map((w) => [w.name, w.name])],
      params.warehouse,
    );
  const states = {
    orders:
      "pending reserved confirmed shipped delivered cancelled expired returned",
    jobs: "pending processing retry completed failed",
    shipments: "in_transit delivered",
    sync: "completed processing partial failed",
    imports: "pending processing completed failed",
  }[page];
  return states
    ? select(
        "status",
        [["", "All statuses"], ...states.split(" ").map((s) => [s, s])],
        params.status,
      )
    : "";
}
function navigate(change) {
  const hash = "#" + page + "?" + new URLSearchParams({ ...params, page: 1, ...change });
  if (location.hash === hash) return render();
  location.hash = hash;
}
async function render() {
  const seq = ++version;
  modal.close();
  $("aside").classList.remove("open");
  const [route, q] = location.hash.slice(1).split("?");
  page = Object.hasOwn(names, route) ? route : "dashboard";
  params = Object.fromEntries(new URLSearchParams(q));
  document.title = names[page] + " · StockBridge";
  $(".bar b").textContent = names[page];
  document
    .querySelectorAll("nav a")
    .forEach((a) =>
      a.classList.toggle(
        "current",
        a.hash ===
          "#" +
            ({ movements: "inventory", sync: "marketplaces" }[page] || page),
      ),
    );
  const area = $("section");
  const scope = params.scope === "low" ? "Low stock" : params.scope === "sync" ? "Sync jobs" : "";
  const context = scope ? scope + " · " + link(page, "Clear filter") : "";
  area.innerHTML = "<p>Loading records…</p>";
  const actions = {
    dashboard: btn("＋ New order", "order"),
    orders: btn("＋ New order", "order"),
    inventory: btn("Move stock", "stock"),
    products: btn("＋ Add product", "product"),
    imports: btn("Upload CSV", "upload"),
  };
  const descriptions = {
    dashboard: accessSummary(),
    imports: canEdit() ? "Upload up to 25 MB. Refresh to see completed batches." : "View batches and download error reports.",
    marketplaces: canEdit() ? "Manage orders and stock for connected demo channels." : "View channels and sync history.",
    jobs: user.role === "admin" ? "Monitor scheduled work and retry failed jobs." : "View scheduled work and attempts. Only administrators can retry failed jobs.",
  };
  const head = `<div class="head"><div><h1>${names[page]}</h1><p>${context || descriptions[page] || ""}</p></div><div class="title">${page === "inventory" ? link("movements", "Movement log") : page === "marketplaces" ? link("sync", "Sync history") : ""}${canEdit() ? actions[page] || "" : ""}</div></div>`;
  try {
    if (page === "settings") {
      area.innerHTML =
        head +
        `<article class="panel pad"><h2>${esc(user.login)} · ${esc(user.role)}</h2><p>${accessSummary()}</p><p>Local environment · USD · UTC · 30 minute reservations</p><p>Warehouses: ${warehouses.map((w) => esc(w.name)).join(", ")}</p><br>${canEdit() ? btn("Generate API token", "token") : ""}<p id="secret"></p></article>`;
      return;
    }
    delete params.sku;
    const d = await api(page + "?" + new URLSearchParams(params));
    if (seq !== version) return;
    if (page === "dashboard") {
      area.innerHTML = head + dashboard(d);
      return;
    }
    rows = d.rows;
    const pages = Math.max(1, Math.ceil(d.total / (params.limit || 15)));
    area.innerHTML =
      head +
      `<article class="panel"><form class="tools"><input name="q" placeholder="Search records…" aria-label="Search" value="${esc(params.q)}">${filter()}<button>Search</button>${btn("Refresh", "refresh", "")}</form>${table(page, rows, d.sorts)}<div class="row"><p>${number(d.total)} ${d.total === 1 ? "record" : "records"} · Page ${d.page} of ${pages}</p><div class="title">${d.page > 1 ? btn("Previous", "page:" + (d.page - 1), "") : ""}${d.page < pages ? btn("Next", "page:" + (d.page + 1), "") : ""}</div></div></article>`;
    $(".tools").onsubmit = (e) => {
      e.preventDefault();
      navigate(Object.fromEntries(new FormData(e.target)));
    };
  } catch (e) {
    if (seq !== version) return;
    area.innerHTML =
      head +
      '<p class="error">' +
      esc(e.message) +
      "</p>" +
      btn("Retry", "refresh");
  }
}
const field = (key, label, value = "", opts = "required") =>
  `<label>${label}<input name="${key}" value="${esc(value)}" ${opts}></label>`;
const wh = (k) =>
  select(
    k,
    warehouses.map((w) => [w.id, w.name]),
  );
function dialog(title, html, submit, save = "Save") {
  modal.oninput = null;
  modal.innerHTML = `<div class="head"><h2>${title}</h2>${btn("Close", "close", "link")}</div><form><div class="grid">${html}<p class="error full"></p>${submit ? `<button class="primary full">${save}</button>` : ""}</div></form>`;
  if (!modal.open) modal.showModal();
  const form = $("dialog form");
  let key = crypto.randomUUID();
  form.oninput = () => (key = crypto.randomUUID());
  form.onsubmit = async (e) => {
    e.preventDefault();
    if (!submit || form.dataset.saving) return;
    form.dataset.saving = "true";
    const b = form.querySelector("button.primary");
    b.disabled = true;
    try {
      await submit(new FormData(form), key);
      if (!form.isConnected || !modal.open) return;
      modal.close();
      notify("Saved successfully");
      render();
    } catch (err) {
      form.querySelector(".error").textContent = err.message;
    } finally {
      delete form.dataset.saving;
      b.disabled = false;
    }
  };
}
async function product(id) {
  const seq = version;
  const p = id ? await api("products/" + id) : {};
  if (seq !== version) return;
  const html =
    ["sku", "name", "manufacturer", "model", "category"]
      .map((k) => field(k, labels[k] || k[0].toUpperCase() + k.slice(1), p[k]))
      .join("") +
    `<label>Condition${select(
      "grade",
      ["New", "Refurbished", "Used"].map((x) => [x, x]),
      p.grade,
    )}</label>` +
    ["cost", "price"]
      .map((k) =>
        field(
          k,
          k === "cost" ? "Purchase cost ($)" : "Selling price ($)",
          p[k],
          'type="number" min="0" step=".01" required',
        ),
      )
      .join("") +
    `<label>Status${select(
      "active",
      [
        [1, "Active"],
        [0, "Inactive"],
      ],
      p.active,
    )}</label><label class="full">Description<textarea name="description">${esc(p.description)}</textarea></label>`;
  // Keep the exact last attempt if the merged write commits but its reply is lost.
  let attempt;
  dialog(
    id ? "Product · " + esc(p.sku) : "New product",
    html,
    canEdit()
      ? async (f, key) => {
          if (!id) return api("products", Object.fromEntries(f), "POST", key);
          const changes = Object.fromEntries(
            [...f].filter(([field, value]) => value !== String(p[field])),
          );
          if (!Object.keys(changes).length) throw Error("No changes to save.");
          if (attempt?.key !== key)
            attempt = { key, body: { ...changes, expected_version: p.version } };
          const send = () => api("products/" + id, attempt.body, "PATCH", key);
          try {
            return await send();
          } catch (error) {
            if (error.status !== 409 || error.field !== "expected_version") throw error;
            const latest = await api("products/" + id);
            if (Object.keys(changes).some((field) => latest[field] !== p[field])) throw error;
            attempt.body.expected_version = latest.version;
            return send();
          }
        }
      : null,
  );
  if (!canEdit())
    modal
      .querySelectorAll("input,textarea,select")
      .forEach((el) => (el.disabled = true));
}
async function lookup() {
  let i = 0;
  const input = modal.querySelector("input[list]");
  const list = $("#skus");
  const search = async (text) => {
    const n = ++i;
    const data = await api("products?limit=50&q=" + encodeURIComponent(text));
    if (i === n && list.isConnected)
      list.innerHTML = data.rows
        .map((r) => `<option value="${esc(r.sku)}">${esc(r.name)}</option>`)
        .join("");
  };
  modal.oninput = (e) => {
    if (e.target.list) search(e.target.value).catch(() => {});
  };
  if (input) await search("");
}
async function resolveSku(sku) {
  const p = await api("products?sku=" + encodeURIComponent(sku));
  return p.id;
}
const sku = () =>
  field(
    "sku",
    "Product SKU",
    "",
    'required list="skus" placeholder="Type SKU"',
  );
const line = () =>
  sku() + field("quantity", "Quantity", "1", 'required type="number" min="1"');
async function order(id) {
  if (!id) {
    dialog(
      "New order",
      field("customer", "Customer reference") +
        "<label>Warehouse" +
        wh("warehouse_id") +
        '</label><datalist id="skus"></datalist><div id="lines" class="grid full">' +
        line() +
        "</div>" +
        btn("＋ Add item", "add", "link") +
        '<label>Reserve now<input type="checkbox" name="reserve" checked></label>',
      async (f, key) => {
        const items = await Promise.all(
          f
            .getAll("sku")
            .map(async (s, i) => ({
              product_id: await resolveSku(s),
              quantity: f.getAll("quantity")[i],
            })),
        );
        return api(
          "orders",
          {
            customer: f.get("customer"),
            warehouse_id: f.get("warehouse_id"),
            reserve: f.has("reserve"),
            items,
          },
          "POST",
          key,
        );
      },
      "Create order",
    );
    await lookup();
    return;
  }
  const seq = version;
  const o = await api("orders/" + id);
  if (seq !== version) return;
  const actions =
    {
      pending: ["reserve", "cancel"],
      reserved: ["confirm", "cancel"],
      confirmed: ["ship", "cancel"],
      shipped: ["deliver"],
      delivered: ["return"],
    }[o.status] || [];
  dialog(
    "Order SB-" + id,
    `<div>${esc(o.customer)}</div><div>${badge(o.status)}</div><p class="full">${esc(warehouses.find((w) => w.id === o.warehouse_id)?.name)} · ${esc(o.external_id || "Direct")} ${o.expires_at ? "· Expires " + esc(o.expires_at) + " UTC" : ""}${o.tracking ? " · " + esc(o.tracking) : ""}</p>
 ${o.items.map((r) => `<div>${btn("Product #" + r.product_id, "product:" + r.product_id, "link")}</div><div>${r.quantity} × ${money(r.price)}</div>`).join("")}<h2 class="full">Total ${money(o.total)}</h2>
 ${canEdit() ? actions.map((a) => btn(a[0].toUpperCase() + a.slice(1), "orders/" + id + "/" + a, a === "cancel" ? "" : "primary")).join("") : ""}`,
  );
}
async function act(action, button) {
  const [k, id] = action.split(":");
  switch (k) {
    case "menu":
      return $("aside").classList.toggle("open");
    case "logout":
      await api("logout", {});
      sessions?.postMessage("logout");
      location.hash = "";
      location.reload();
      return;
    case "close":
      return modal.close();
    case "sort":
      return navigate({
        sort: id,
        dir: params.sort === id && params.dir === "asc" ? "desc" : "asc",
      });
    case "page":
      return navigate({ page: id });
    case "refresh":
      return render();
    case "product":
      return product(id);
    case "order":
      return order(id);
    case "add":
      $("#lines").insertAdjacentHTML("beforeend", '<div class="full grid">' + line() + btn("Remove item", "remove", "link") + "</div>");
      return;
    case "remove":
      button.parentElement.remove();
      return;
    case "stock":
      dialog(
        "Move stock",
        `<label>Operation${select("op", [
          ["receive", "Receive"],
          ["adjust", "Adjust (+ / −)"],
          ["transfer", "Transfer"],
        ])}</label>${sku()}<datalist id="skus"></datalist><label>Warehouse${wh("warehouse_id")}</label><label id="to">Destination${wh("destination")}</label>` +
          field("quantity", "Quantity", "1", 'required type="number"') +
          field("reason", "Reason", "", 'maxlength="255"'),
        async (f, key) => {
          const a = Object.fromEntries(f);
          a.product_id = await resolveSku(a.sku);
          return api("inventory/" + a.op, a, "POST", key);
        },
      );
      const op = $("[name=op]");
      op.onchange = () =>
        ($("#to").style.display = op.value === "transfer" ? "grid" : "none");
      op.onchange();
      return lookup();
    case "upload":
      return dialog(
        "Product import",
        '<p class="full">Columns in order: sku, name, manufacturer, model, category, grade, description, cost, price</p><input class="full" name="file" type="file" accept=".csv" required><label>Delimiter' +
          select("delimiter", [
            [",", "Comma"],
            [";", "Semicolon"],
            ["|", "Pipe"],
          ]) +
          '</label><label>Dry run<input type="checkbox" name="dry_run" checked></label>',
        (f) => api("imports", f),
        "Queue import",
      );
    case "token":
      if (confirm("Generate a new access token?"))
        $("#secret").innerHTML =
          "<br>Copy now. This token is shown once.<br><code>" +
          esc((await api("token", {})).token) +
          "</code>";
      return;
    default:
      if (confirm("Proceed with " + k.split("/").pop() + "?")) {
        await api(k, {});
        modal.close();
        notify(
          k.startsWith("marketplaces")
            ? "Queued. Check Background Jobs."
            : "Update saved",
        );
        render();
      }
  }
}
document.addEventListener("click", async (e) => {
  if (e.target.closest("nav a")) $("aside").classList.remove("open");
  const b = e.target.closest("[data-act]");
  if (!b) {
    if (!e.target.closest("aside")) $("aside")?.classList.remove("open");
    return;
  }
  e.preventDefault();
  b.disabled = true;
  try {
    await act(b.dataset.act, b);
  } catch (err) {
    if (modal.open) $("dialog .error").textContent = err.message;
    else notify(err.message);
  } finally {
    b.disabled = false;
  }
});
window.onhashchange = () => {
  if (user) render();
};
async function start() {
  csrf = (await api("csrf")).csrf;
  try {
    user = await api("me");
  } catch {
    app.innerHTML = `<form class="login">${brand}<h1>Sign in</h1><p>Inventory &amp; marketplace management</p>${field("login", "Username", "", 'required autocomplete="username"') + field("password", "Password", "", 'type="password" required autocomplete="current-password"')}<button class="primary">Sign in</button><p class="error"></p></form>`;
    $(".login").onsubmit = async (e) => {
      e.preventDefault();
      try {
        user = await api("login", Object.fromEntries(new FormData(e.target)));
        csrf = user.csrf;
        sessions?.postMessage("login");
        warehouses = await api("warehouses");
        shell();
      } catch (err) {
        $(".error").textContent = err.message;
      }
    };
    return;
  }
  warehouses = await api("warehouses");
  shell();
}
start().catch((e) => (app.textContent = e.message));
