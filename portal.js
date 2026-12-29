const api = window.IceberryAPI;
const authView = document.querySelector("#auth-view");
const portalApp = document.querySelector("#portal-app");
const authFeedback = document.querySelector("#auth-feedback");
const workspace = document.querySelector("#workspace");
const workspaceTitle = document.querySelector("#workspace-title");
const workspaceSubtitle = document.querySelector("#workspace-subtitle");
const navigation = document.querySelector("#portal-navigation");
const recordDialog = document.querySelector("#record-dialog");
const recordForm = document.querySelector("#record-form");
const toastElement = document.querySelector("#portal-toast");

let currentUser = null;
let currentSection = "overview";
let recordContext = null;
let cachedServices = [];
let notificationTimer;

const adminSections = [
  ["overview", "Overview"],
  ["profile", "My profile"],
  ["users", "Users & customers"],
  ["customers", "Customer details"],
  ["employees", "Team"],
  ["services", "Services"],
  ["projects", "Projects"],
  ["service-requests", "Service requests"],
  ["invoices", "Invoices"],
  ["blog-posts", "Blog"],
  ["jobs", "Careers"],
  ["job-applications", "Applications"],
  ["contact-messages", "Messages"],
  ["tickets", "Support tickets"],
  ["settings", "Website settings"],
  ["audit", "Audit log"],
];

const customerSections = [
  ["overview", "Overview"],
  ["projects", "My projects"],
  ["requests", "Request a service"],
  ["invoices", "My invoices"],
  ["support", "Support tickets"],
  ["profile", "Account settings"],
];

const fieldDefinitions = {
  services: [
    { name: "title", label: "Service title", required: true },
    { name: "slug", label: "URL slug (optional)" },
    {
      name: "description",
      label: "Description",
      type: "textarea",
      required: true,
    },
    { name: "category", label: "Category" },
    { name: "active", label: "Published", type: "checkbox" },
  ],
  projects: [
    { name: "customer_id", label: "Customer ID (optional)", type: "number" },
    { name: "title", label: "Project name", required: true },
    { name: "description", label: "Description", type: "textarea" },
    { name: "category", label: "Category" },
    { name: "technologies", label: "Technologies" },
    {
      name: "status",
      label: "Status",
      type: "select",
      options: [
        "pending",
        "under_review",
        "approved",
        "in_progress",
        "testing",
        "completed",
        "cancelled",
      ],
    },
    { name: "is_demo", label: "Demonstration project", type: "checkbox" },
    { name: "start_date", label: "Start date", type: "date" },
    { name: "due_date", label: "Due date", type: "date" },
  ],
  users: [
    { name: "full_name", label: "Full name", required: true },
    { name: "email", label: "Email address", type: "email", required: true },
    { name: "phone", label: "Phone" },
    {
      name: "role",
      label: "Role",
      type: "select",
      options: ["customer", "staff"],
      required: true,
    },
    { name: "organization", label: "Organization (customers)" },
    {
      name: "password",
      label: "Temporary password (12+ characters)",
      type: "password",
      required: true,
      createOnly: true,
    },
    { name: "active", label: "Account active", type: "checkbox" },
  ],
  employees: [
    {
      name: "user_id",
      label: "Linked staff user ID (optional)",
      type: "number",
    },
    { name: "title", label: "Job title", required: true },
    { name: "bio", label: "Biography", type: "textarea" },
    { name: "active", label: "Visible on team page", type: "checkbox" },
  ],
  blog: [
    { name: "title", label: "Article title", required: true },
    { name: "slug", label: "URL slug (optional)" },
    { name: "excerpt", label: "Short summary", type: "textarea" },
    {
      name: "body",
      label: "Article content",
      type: "textarea",
      required: true,
    },
    { name: "published", label: "Published", type: "checkbox" },
  ],
  jobs: [
    { name: "title", label: "Position title", required: true },
    { name: "location", label: "Location" },
    { name: "employment_type", label: "Employment type" },
    {
      name: "description",
      label: "Role description",
      type: "textarea",
      required: true,
    },
    { name: "requirements", label: "Requirements", type: "textarea" },
    { name: "active", label: "Accepting applications", type: "checkbox" },
  ],
  "job-applications": [
    {
      name: "status",
      label: "Status",
      type: "select",
      options: ["new", "reviewing", "interview", "rejected", "accepted"],
    },
  ],
  tickets: [
    {
      name: "status",
      label: "Status",
      type: "select",
      options: [
        "open",
        "in_progress",
        "waiting_customer",
        "resolved",
        "closed",
      ],
    },
    {
      name: "priority",
      label: "Priority",
      type: "select",
      options: ["low", "medium", "high", "urgent"],
    },
    { name: "assigned_to", label: "Assigned staff user ID", type: "number" },
  ],
  "service-requests": [
    {
      name: "status",
      label: "Status",
      type: "select",
      options: [
        "pending",
        "under_review",
        "approved",
        "in_progress",
        "completed",
        "cancelled",
      ],
    },
  ],
  customers: [
    { name: "full_name", label: "Full name" },
    { name: "organization", label: "Organization" },
    { name: "address", label: "Address", type: "textarea" },
    { name: "phone", label: "Phone" },
    { name: "active", label: "Account active", type: "checkbox" },
  ],
};

const sectionTitles = Object.fromEntries([
  ...adminSections,
  ...customerSections,
]);

function escapeHtml(value) {
  return String(value ?? "").replace(
    /[&<>"']/g,
    (character) =>
      ({
        "&": "&amp;",
        "<": "&lt;",
        ">": "&gt;",
        '"': "&quot;",
        "'": "&#39;",
      })[character],
  );
}

function showToast(message) {
  toastElement.textContent = message;
  toastElement.classList.add("show");
  clearTimeout(notificationTimer);
  notificationTimer = setTimeout(
    () => toastElement.classList.remove("show"),
    3200,
  );
}

function setAuthFeedback(message, error = false) {
  authFeedback.textContent = message;
  authFeedback.classList.toggle("error", error);
}

function switchAuth(view) {
  const views = {
    login: document.querySelector("#login-form"),
    register: document.querySelector("#register-form"),
    forgot: document.querySelector("#forgot-form"),
    reset: document.querySelector("#reset-form"),
  };
  Object.entries(views).forEach(([name, form]) => {
    form.hidden = name !== view;
  });
  document.querySelectorAll(".auth-tab").forEach((tab) => {
    tab.classList.toggle("active", tab.dataset.authTab === view);
  });
  setAuthFeedback("");
}

document.querySelectorAll("[data-auth-tab]").forEach((button) => {
  button.addEventListener("click", () => switchAuth(button.dataset.authTab));
});

async function submitAuthForm(
  form,
  path,
  transform = (data) => data,
  successMessage = "",
) {
  if (!form.reportValidity()) return;
  const button = form.querySelector('[type="submit"]');
  button.disabled = true;
  setAuthFeedback("Please wait…");
  try {
    const data = Object.fromEntries(new FormData(form));
    const response = await api.request(path, {
      method: "POST",
      body: transform(data),
    });
    if (response.user) {
      currentUser = response.user;
      api.setCsrf(response.csrf);
      form.reset();
      await showPortal();
    } else {
      setAuthFeedback(
        response.development_reset_url
          ? `${response.message} Development reset link: ${response.development_reset_url}`
          : response.message || successMessage || "Request complete.",
      );
      if (path === "password/reset") {
        history.replaceState(null, "", "/portal.html");
        switchAuth("login");
      }
    }
  } catch (error) {
    setAuthFeedback(error.message, true);
  } finally {
    button.disabled = false;
  }
}

document.querySelector("#login-form").addEventListener("submit", (event) => {
  event.preventDefault();
  submitAuthForm(event.currentTarget, "login");
});
document.querySelector("#register-form").addEventListener("submit", (event) => {
  event.preventDefault();
  submitAuthForm(event.currentTarget, "register");
});
document.querySelector("#forgot-form").addEventListener("submit", (event) => {
  event.preventDefault();
  submitAuthForm(event.currentTarget, "password/forgot");
});
document.querySelector("#reset-form").addEventListener("submit", (event) => {
  event.preventDefault();
  submitAuthForm(event.currentTarget, "password/reset", (data) => ({
    token: new URLSearchParams(location.search).get("token"),
    password: data.password,
  }));
});

function buildNavigation(sections) {
  navigation.innerHTML = sections
    .map(
      ([id, label]) => `
    <button class="portal-nav-button${id === currentSection ? " active" : ""}" type="button" data-nav="${escapeHtml(id)}">${escapeHtml(label)}</button>
  `,
    )
    .join("");
}

async function showPortal() {
  authView.hidden = true;
  portalApp.hidden = false;
  document.querySelector("#logout-button").hidden = false;
  document.querySelector("#notifications-button").hidden = false;
  document.querySelector("#user-name").textContent = currentUser.full_name;
  document.querySelector("#user-role").textContent = currentUser.role;
  document.querySelector("#user-initial").textContent = currentUser.full_name
    .slice(0, 1)
    .toUpperCase();
  const sections =
    currentUser.role === "customer" ? customerSections : adminSections;
  buildNavigation(sections);
  await loadSection(currentSection);
  refreshNotificationCount();
}

async function loadSection(section) {
  currentSection = section;
  document.querySelectorAll(".portal-nav-button").forEach((button) => {
    button.classList.toggle("active", button.dataset.nav === section);
  });
  workspaceTitle.textContent = sectionTitles[section] || "Overview";
  workspaceSubtitle.textContent =
    currentUser.role === "customer"
      ? "Your projects, requests, and conversations with Iceberry."
      : "Manage your team, customers, and work.";
  workspace.innerHTML = '<div class="portal-loading">Loading…</div>';
  document.querySelector("#workspace-actions").innerHTML = "";

  try {
    if (currentUser.role === "customer") {
      await loadCustomerSection(section);
    } else if (section === "overview") {
      await loadAdminOverview();
    } else {
      await loadAdminModule(section);
    }
  } catch (error) {
    workspace.innerHTML = `<div class="portal-empty">${escapeHtml(error.message)}</div>`;
  }
}

function metricCard(label, value, note = "") {
  return `<div class="metric-card"><span>${escapeHtml(label)}</span><b>${escapeHtml(value)}</b><small>${escapeHtml(note)}</small></div>`;
}

async function loadAdminOverview() {
  const { overview } = await api.request("admin/overview");
  const metricNames = [
    ["customers", "Customers", "Registered customer accounts"],
    ["projects", "Projects", "All managed projects"],
    ["active_projects", "Active projects", "Approved, in progress, or testing"],
    ["completed_projects", "Completed", "Projects marked completed"],
    ["service_requests", "Pending requests", "Awaiting review or approval"],
    ["invoices", "Invoices", "Issued invoices"],
    ["unread_messages", "New messages", "Contact messages not read"],
    ["new_applications", "Applications", "New career submissions"],
    ["open_tickets", "Open tickets", "Tickets needing a response"],
  ];
  const maximum = Math.max(
    1,
    ...metricNames.map(([key]) => Number(overview[key] || 0)),
  );
  workspace.innerHTML = `
    <div class="metric-grid">${metricNames.map(([key, label]) => metricCard(label, overview[key] ?? 0, key === "service_requests" ? "Needs review" : "")).join("")}</div>
    <section class="portal-panel"><h2>Workload at a glance</h2><div class="chart-bars">${metricNames
      .slice(1, 5)
      .map(
        ([key, label]) => `
      <div class="chart-bar-row"><span>${escapeHtml(label)}</span><div class="chart-bar-track"><div class="chart-bar" style="width:${Math.min(100, (Number(overview[key] || 0) / maximum) * 100)}%"></div></div><b>${Number(overview[key] || 0)}</b></div>
    `,
      )
      .join("")}</div></section>
    <section class="portal-panel"><h2>Quick links</h2><div class="quick-link-row">
      <button class="portal-button" type="button" data-nav="projects">Manage projects</button>
      <button class="portal-button" type="button" data-nav="service-requests">Review service requests</button>
      <button class="portal-button" type="button" data-nav="contact-messages">Review messages</button>
      <button class="portal-button" type="button" data-nav="tickets">Open support queue</button>
    </div></section>
  `;
}

const moduleLabels = {
  users: "Users",
  customers: "Customer details",
  employees: "Team profiles",
  services: "Services",
  projects: "Projects",
  "service-requests": "Service requests",
  invoices: "Invoices",
  "blog-posts": "Blog posts",
  jobs: "Career vacancies",
  "job-applications": "Job applications",
  "contact-messages": "Contact messages",
  tickets: "Support tickets",
  settings: "Website settings",
  audit: "Audit log",
};

const apiResource = { blog: "blog-posts" };

async function loadAdminModule(module) {
  const resource = apiResource[module] || module;
  if (module === "settings") {
    const { settings } = await api.request("admin/settings");
    renderSettings(settings);
    return;
  }
  if (module === "audit") {
    const { items } = await api.request("admin/audit");
    workspace.innerHTML = renderTable(items, module, true);
    return;
  }
  const { items } = await api.request(`admin/${resource}`);
  const createable = ![
    "customers",
    "job-applications",
    "contact-messages",
    "tickets",
    "service-requests",
  ].includes(resource);
  document.querySelector("#workspace-actions").innerHTML = createable
    ? `<button class="button button-primary portal-new-button" type="button" data-new="${escapeHtml(resource)}">Add ${escapeHtml(moduleLabels[resource] || resource)} <span>+</span></button>`
    : "";
  workspace.innerHTML = `
    <section class="portal-panel">
      <div class="portal-toolbar"><h2>${escapeHtml(moduleLabels[resource] || resource)} <span class="result-count">(${items.length})</span></h2>
        <input class="module-search" type="search" placeholder="Search this list…" aria-label="Search module list" />
      </div>
      ${items.length ? renderTable(items, resource) : `<div class="portal-empty">No records yet. ${createable ? "Use the button above to add one." : ""}</div>`}
    </section>
  `;
}

function renderTable(items, resource, readOnly = false) {
  if (!items.length) return '<div class="portal-empty">No records found.</div>';
  const keys = Object.keys(items[0])
    .filter(
      (key) =>
        ![
          "password_hash",
          "body",
          "requirements",
          "address",
          "notes",
          "details",
        ].includes(key),
    )
    .slice(0, 7);
  const header = keys
    .map((key) => `<th>${escapeHtml(key.replaceAll("_", " "))}</th>`)
    .join("");
  const rows = items
    .map((item) => {
      const id = item.id ?? item.customer_id;
      const values = keys
        .map((key) => {
          const value = item[key];
          if (key === "cv_upload_id" && value)
            return `<td><a href="/api/files/${Number(value)}" target="_blank" rel="noopener">Download CV</a></td>`;
          if (["active", "published", "is_demo"].includes(key))
            return `<td>${value ? "Yes" : "No"}</td>`;
          return `<td>${escapeHtml(value ?? "—")}</td>`;
        })
        .join("");
      let actions = "";
      if (!readOnly) {
        if (resource === "contact-messages") {
          actions += `<button class="portal-button" type="button" data-view-message="${Number(id)}">View</button>`;
          actions += item.read_at
            ? '<span class="status-pill">Read</span>'
            : `<button class="portal-button" type="button" data-mark-read="${Number(id)}">Mark read</button>`;
        }
        if (resource === "job-applications" && item.cv_upload_id) {
          actions += `<a class="portal-button" href="/api/files/${Number(item.cv_upload_id)}" target="_blank" rel="noopener">Download CV</a>`;
        }
        if (resource === "tickets") {
          actions += `<button class="portal-button" type="button" data-ticket-manage="${Number(id)}">Reply / update</button>`;
        } else if (resource === "projects") {
          actions += `<button class="portal-button" type="button" data-project-update="${Number(id)}">Post update</button>`;
        } else if (
          ![
            "job-applications",
            "contact-messages",
            "service-requests",
          ].includes(resource)
        ) {
          actions += `<button class="portal-button" type="button" data-edit="${escapeHtml(resource)}" data-id="${Number(id)}">Edit</button>`;
        } else if (resource === "service-requests") {
          actions += `<button class="portal-button" type="button" data-edit="${escapeHtml(resource)}" data-id="${Number(id)}">Update status</button>`;
        }
        if (resource === "employees")
          actions += `<button class="portal-button" type="button" data-upload-photo="${Number(id)}">Upload photo</button>`;
        if (
          [
            "services",
            "projects",
            "employees",
            "blog-posts",
            "jobs",
            "invoices",
            "contact-messages",
            "job-applications",
            "service-requests",
          ].includes(resource)
        ) {
          actions += `<button class="portal-button danger" type="button" data-delete="${escapeHtml(resource)}" data-id="${Number(id)}">Delete</button>`;
        }
      }
      return `<tr data-searchable="${escapeHtml(Object.values(item).join(" "))}">${values}<td class="actions">${actions || "—"}</td></tr>`;
    })
    .join("");
  return `<div class="table-wrap"><table class="portal-table"><thead><tr>${header}<th>Actions</th></tr></thead><tbody>${rows}</tbody></table></div>`;
}

function renderSettings(settings) {
  const entries = Object.entries(settings);
  workspace.innerHTML = `
    <section class="portal-panel"><h2>Company and website details</h2>
      <div class="table-wrap"><table class="portal-table"><thead><tr><th>Setting</th><th>Current value</th><th>Action</th></tr></thead><tbody>
      ${entries.map(([key, value]) => `<tr><td>${escapeHtml(key.replaceAll("_", " "))}</td><td>${escapeHtml(value)}</td><td><button class="portal-button" type="button" data-edit-setting="${escapeHtml(key)}" data-value="${escapeHtml(value)}">Edit</button></td></tr>`).join("")}
      </tbody></table></div>
    </section>
    <section class="portal-panel"><h2>Configuration</h2><p class="job-empty">Sensitive credentials and payment-provider secrets belong in server environment variables—not website settings.</p></section>
  `;
}

function openRecordDialog(resource, record = null) {
  const title = record
    ? `Edit ${moduleLabels[resource] || resource}`
    : `Add ${moduleLabels[resource] || resource}`;
  recordContext = {
    resource,
    id: record?.id ?? record?.customer_id ?? null,
    record,
    mode: record ? "edit" : "create",
  };
  document.querySelector("#record-title").textContent = title;
  if (resource === "invoices") {
    renderInvoiceForm(record);
    recordDialog.showModal();
    return;
  }
  const definitionKey = resource === "blog-posts" ? "blog" : resource;
  const definitions = fieldDefinitions[definitionKey] || [];
  recordForm.innerHTML =
    definitions
      .filter((field) => !(field.createOnly && record))
      .map((field) => inputMarkup(field, record?.[field.name]))
      .join("") +
    '<div class="record-error" id="record-error"></div><button class="button button-primary" type="submit">Save changes <span>→</span></button>';
  recordDialog.showModal();
}

function inputMarkup(field, value) {
  const id = `record-${field.name}`;
  const required = field.required && value === undefined ? " required" : "";
  if (field.type === "checkbox") {
    return `<label class="form-check"><input id="${id}" name="${escapeHtml(field.name)}" type="checkbox"${value ? " checked" : ""} />${escapeHtml(field.label)}</label>`;
  }
  if (field.type === "select") {
    const options = field.options
      .map(
        (option) =>
          `<option value="${escapeHtml(option)}"${value === option ? " selected" : ""}>${escapeHtml(option.replaceAll("_", " "))}</option>`,
      )
      .join("");
    return `<label>${escapeHtml(field.label)}<select id="${id}" name="${escapeHtml(field.name)}"${required}>${options}</select></label>`;
  }
  if (field.type === "textarea") {
    return `<label>${escapeHtml(field.label)}<textarea id="${id}" name="${escapeHtml(field.name)}"${required}>${escapeHtml(value ?? "")}</textarea></label>`;
  }
  return `<label>${escapeHtml(field.label)}<input id="${id}" name="${escapeHtml(field.name)}" type="${escapeHtml(field.type || "text")}" value="${escapeHtml(value ?? "")}"${required} /></label>`;
}

function renderInvoiceForm(record = null) {
  const items = record?.items?.length
    ? record.items
    : [{ description: "", quantity: 1, unit_price: "" }];
  recordForm.innerHTML = `
    <label>Customer ID<input name="customer_id" type="number" min="1" value="${escapeHtml(record?.customer_id ?? "")}" required${record ? " readonly" : ""} /></label>
    <label>Project ID (optional)<input name="project_id" type="number" min="1" value="${escapeHtml(record?.project_id ?? "")}" /></label>
    <label>Invoice number<input name="invoice_number" value="${escapeHtml(record?.invoice_number ?? "")}" required maxlength="64"${record ? " readonly" : ""} /></label>
    <div class="form-row"><label>Issue date<input name="issue_date" type="date" value="${escapeHtml(record?.issue_date ?? "")}" required /></label><label>Due date<input name="due_date" type="date" value="${escapeHtml(record?.due_date ?? "")}" required /></label></div>
    <div class="form-row"><label>Currency<input name="currency" value="${escapeHtml(record?.currency ?? "KES")}" minlength="3" maxlength="3" required /></label><label>Tax rate (%)<input name="tax_rate" type="number" min="0" max="100" step="0.01" value="${escapeHtml(record?.tax_rate ?? 0)}" /></label></div>
    <div class="portal-toolbar"><h3>Line items</h3><button class="portal-button" type="button" data-add-invoice-line${record?.paid_amount > 0 ? " disabled" : ""}>Add line</button></div>
    <div id="invoice-lines">${items.map((item, index) => invoiceItemMarkup(item, index, record?.paid_amount > 0)).join("")}</div>
    <label>Notes<textarea name="notes">${escapeHtml(record?.notes ?? "")}</textarea></label>
    <div class="record-error" id="record-error"></div><button class="button button-primary" type="submit">${record ? "Save invoice" : "Create invoice"} <span>→</span></button>
  `;
}

function invoiceItemMarkup(item, index, locked = false) {
  const disabled = locked ? " disabled" : "";
  return `<div class="invoice-line" data-line="${index}">
    <label>Description<input name="item_description_${index}" value="${escapeHtml(item.description)}" required${disabled} /></label>
    <div class="form-row"><label>Quantity<input name="item_quantity_${index}" type="number" min="0.01" step="0.01" value="${escapeHtml(item.quantity)}" required${disabled} /></label><label>Unit price<input name="item_price_${index}" type="number" min="0" step="0.01" value="${escapeHtml(item.unit_price)}" required${disabled} /></label></div>
    <button class="portal-button danger" type="button" data-remove-invoice-line="${index}"${index === 0 || locked ? " disabled" : ""}>Remove line</button>
  </div>`;
}

async function saveRecord(event) {
  event.preventDefault();
  if (!recordForm.reportValidity()) return;
  const errorContainer = document.querySelector("#record-error");
  const submitButton = recordForm.querySelector('[type="submit"]');
  submitButton.disabled = true;
  errorContainer.textContent = "";
  const values = Object.fromEntries(new FormData(recordForm));
  const inputs = [...recordForm.querySelectorAll('input[type="checkbox"]')];
  inputs.forEach((input) => {
    values[input.name] = input.checked;
  });
  Object.keys(values).forEach((key) => {
    if (["customer_id", "project_id", "user_id", "assigned_to"].includes(key))
      values[key] = values[key] === "" ? null : Number(values[key]);
  });
  if (recordContext.resource === "invoices") {
    if (recordContext.mode === "create" || !recordContext.record?.paid_amount) {
      values.items = [...recordForm.querySelectorAll(".invoice-line")].map(
        (line) => {
          const index = line.dataset.line;
          return {
            description: values[`item_description_${index}`],
            quantity: Number(values[`item_quantity_${index}`]),
            unit_price: Number(values[`item_price_${index}`]),
          };
        },
      );
    }
    Object.keys(values)
      .filter((key) => key.startsWith("item_"))
      .forEach((key) => delete values[key]);
    values.customer_id = Number(values.customer_id);
    if (values.project_id) values.project_id = Number(values.project_id);
    values.tax_rate = Number(values.tax_rate);
  }
  if (recordContext.resource === "customers") {
    values.active = values.active ?? recordContext.record?.active;
  }
  const resourcePath =
    recordContext.resource === "blog-posts"
      ? "blog-posts"
      : recordContext.resource;
  const itemId = recordContext.id;
  const endpoint =
    recordContext.resource === "customers"
      ? `admin/customers/${itemId}`
      : recordContext.mode === "edit"
        ? `admin/${resourcePath}/${itemId}`
        : `admin/${resourcePath}`;
  const method = recordContext.mode === "edit" ? "PATCH" : "POST";
  try {
    await api.request(endpoint, { method, body: values });
    recordDialog.close();
    showToast("Saved successfully.");
    if (recordContext.resource === "users" && values.role === "customer") {
      showToast(
        "Account created. Share the temporary password securely with the customer.",
      );
    }
    await loadSection(currentSection);
  } catch (error) {
    errorContainer.textContent = error.message;
  } finally {
    submitButton.disabled = false;
  }
}

function formatCurrency(value, currency = "KES") {
  return new Intl.NumberFormat(undefined, {
    style: "currency",
    currency,
  }).format(Number(value || 0));
}

async function loadCustomerSection(section) {
  if (
    section === "overview" ||
    section === "projects" ||
    section === "requests" ||
    section === "invoices" ||
    section === "support"
  ) {
    const [portal, services] = await Promise.all([
      api.request("portal"),
      api.request("services"),
    ]);
    cachedServices = services.items;
    if (section === "overview") renderCustomerOverview(portal);
    else if (section === "projects") renderCustomerProjects(portal.projects);
    else if (section === "requests")
      renderCustomerRequests(portal.service_requests);
    else if (section === "invoices") renderCustomerInvoices(portal.invoices);
    else renderCustomerSupport(portal.tickets);
    return;
  }
  if (section === "profile") renderProfile();
}

function renderCustomerOverview(portal) {
  workspace.innerHTML = `
    <div class="metric-grid">
      ${metricCard("My projects", portal.projects.length)}
      ${metricCard("Service requests", portal.service_requests.length)}
      ${metricCard("Invoices", portal.invoices.length)}
      ${metricCard("Support tickets", portal.tickets.length)}
    </div>
    <section class="portal-panel"><div class="portal-toolbar"><h2>Recent project work</h2><button class="portal-button" type="button" data-nav="projects">View projects</button></div>
      ${portal.projects.length ? renderCustomerProjectsInline(portal.projects.slice(0, 3)) : '<div class="portal-empty">Your project updates will appear here.</div>'}
    </section>
    <section class="portal-panel"><div class="portal-toolbar"><h2>Need something?</h2><button class="portal-button" type="button" data-nav="requests">Request a service</button></div><p class="job-empty">Send a project request or open a support ticket. Iceberry will follow up through this portal.</p></section>
  `;
}

function renderCustomerProjectsInline(projects) {
  return `<div class="portal-card-grid">${projects
    .map(
      (project) => `
    <article class="project-card"><h3>${escapeHtml(project.title)}</h3><span class="status-pill status-${escapeHtml(project.status)}">${escapeHtml(project.status.replaceAll("_", " "))}</span><p>${escapeHtml(project.description || "No project description yet.")}</p><small>Due ${escapeHtml(project.due_date || "not set")}</small></article>
  `,
    )
    .join("")}</div>`;
}

function renderCustomerProjects(projects) {
  if (!projects.length) {
    workspace.innerHTML =
      '<div class="portal-empty">No projects are assigned to your account yet.</div>';
    return;
  }
  workspace.innerHTML = `<div class="portal-card-grid">${projects
    .map(
      (project) => `
    <article class="project-card">
      <h3>${escapeHtml(project.title)}</h3><span class="status-pill status-${escapeHtml(project.status)}">${escapeHtml(project.status.replaceAll("_", " "))}</span>
      <p>${escapeHtml(project.description || "No description provided.")}</p>
      <p><b>Category:</b> ${escapeHtml(project.category || "—")}<br /><b>Technologies:</b> ${escapeHtml(project.technologies || "—")}<br /><b>Due:</b> ${escapeHtml(project.due_date || "Not set")}</p>
      ${project.updates?.length ? `<h4>Recent updates</h4>${project.updates.map((update) => `<p class="ticket-reply">${escapeHtml(update.message)}<small>${escapeHtml(update.created_at)}</small></p>`).join("")}` : ""}
      <div class="file-list">${(project.files || []).map((file) => `<a href="/api/files/${Number(file.id)}">Download ${escapeHtml(file.original_name)}</a>`).join("")}</div>
      <label class="portal-button upload-button">Upload project file<input type="file" data-project-upload="${Number(project.id)}" hidden /></label>
    </article>
  `,
    )
    .join("")}</div>`;
  workspace.querySelectorAll("[data-project-upload]").forEach((input) => {
    input.addEventListener("change", async () => {
      if (!input.files?.[0]) return;
      const formData = new FormData();
      formData.append("file", input.files[0]);
      try {
        await api.request(`projects/${input.dataset.projectUpload}/files`, {
          method: "POST",
          body: formData,
        });
        showToast("Project file uploaded.");
        await loadSection("projects");
      } catch (error) {
        showToast(error.message);
      } finally {
        input.value = "";
      }
    });
  });
}

function renderCustomerRequests(requests) {
  workspace.innerHTML = `
    <section class="portal-panel"><h2>Request a service</h2>
      <form class="portal-form" id="service-request-form">
        <label>Service<select name="service_id"><option value="">Choose a service (optional)</option>${cachedServices.map((service) => `<option value="${Number(service.id)}">${escapeHtml(service.title)}</option>`).join("")}</select></label>
        <label>Short title<input name="subject" required maxlength="180" /></label>
        <label>Requirements<textarea name="requirements" required minlength="10" maxlength="8000" placeholder="What are you hoping to achieve?"></textarea></label>
        <button class="button button-primary" type="submit">Submit service request <span>→</span></button><div class="form-feedback" aria-live="polite"></div>
      </form>
    </section>
    <section class="portal-panel"><h2>Your requests</h2>${requests.length ? renderTable(requests, "customer-requests", true) : '<div class="portal-empty">You have not submitted a service request yet.</div>'}</section>
  `;
  workspace
    .querySelector("#service-request-form")
    .addEventListener("submit", async (event) => {
      event.preventDefault();
      const form = event.currentTarget;
      if (!form.reportValidity()) return;
      const button = form.querySelector('[type="submit"]');
      button.disabled = true;
      try {
        await api.request("service-requests", {
          method: "POST",
          body: Object.fromEntries(new FormData(form)),
        });
        showToast("Service request submitted.");
        await loadSection("requests");
      } catch (error) {
        form.querySelector(".form-feedback").textContent = error.message;
      } finally {
        button.disabled = false;
      }
    });
}

function renderCustomerInvoices(invoices) {
  if (!invoices.length) {
    workspace.innerHTML =
      '<div class="portal-empty">Invoices will appear here when Iceberry issues one.</div>';
    return;
  }
  workspace.innerHTML = `<div class="portal-card-grid">${invoices
    .map(
      (invoice) => `
    <article class="invoice-card">
      <div class="portal-toolbar"><h3>${escapeHtml(invoice.invoice_number)}</h3><span class="status-pill status-${escapeHtml(invoice.status)}">${escapeHtml(invoice.status.replaceAll("_", " "))}</span></div>
      <p>Issued ${escapeHtml(invoice.issue_date)} · Due ${escapeHtml(invoice.due_date)}</p>
      <p>Subtotal ${formatCurrency(invoice.subtotal, invoice.currency)} · Tax ${formatCurrency(invoice.tax_amount, invoice.currency)}</p>
      <p><b>Total ${formatCurrency(invoice.total, invoice.currency)}</b><br />Paid ${formatCurrency(invoice.paid_amount, invoice.currency)} · Balance ${formatCurrency(Math.max(0, invoice.total - invoice.paid_amount), invoice.currency)}</p>
      <ul>${invoice.items.map((item) => `<li>${escapeHtml(item.description)} — ${escapeHtml(item.quantity)} × ${formatCurrency(item.unit_price, invoice.currency)}</li>`).join("")}</ul>
      <button class="portal-button" type="button" data-print-invoice="${Number(invoice.id)}">Print / Save PDF</button>
      ${
        invoice.status !== "paid"
          ? `<form class="invoice-pay-form" data-invoice="${Number(invoice.id)}">
        <label>Payment amount<input name="amount" type="number" min="0.01" step="0.01" value="${Math.max(0, invoice.total - invoice.paid_amount).toFixed(2)}" required /></label>
        <label>Provider<select name="provider"><option value="mpesa">M-Pesa (pending provider setup)</option><option value="manual">Manual payment (pending verification)</option></select></label>
        <button class="portal-button" type="submit">Record payment request</button>
      </form>`
          : ""
      }
    </article>
  `,
    )
    .join("")}</div>`;
  workspace.querySelectorAll(".invoice-pay-form").forEach((form) => {
    form.addEventListener("submit", async (event) => {
      event.preventDefault();
      const values = Object.fromEntries(new FormData(form));
      try {
        await api.request(`invoices/${form.dataset.invoice}/payments`, {
          method: "POST",
          body: { amount: Number(values.amount), provider: values.provider },
        });
        showToast(
          "Payment request recorded. It remains pending until provider confirmation.",
        );
        await loadSection("invoices");
      } catch (error) {
        showToast(error.message);
      }
    });
  });
  workspace.querySelectorAll("[data-print-invoice]").forEach((button) => {
    button.addEventListener("click", () =>
      printInvoice(
        invoices.find(
          (invoice) => invoice.id === Number(button.dataset.printInvoice),
        ),
      ),
    );
  });
}

function printInvoice(invoice) {
  if (!invoice) return;
  const popup = window.open("", "_blank", "width=800,height=700");
  if (!popup) {
    showToast("Allow pop-ups to print or save your invoice as PDF.");
    return;
  }
  const content = `<!doctype html><html><head><title>Invoice ${escapeHtml(invoice.invoice_number)}</title><style>body{font:14px Arial,sans-serif;max-width:760px;margin:40px auto;color:#17233c}h1{font-size:28px}.muted{color:#66758d}.items{width:100%;border-collapse:collapse;margin:24px 0}.items th,.items td{padding:10px;border-bottom:1px solid #dfe5ef;text-align:left}.total{text-align:right;font-size:20px;font-weight:bold}@media print{button{display:none}}</style></head><body><h1>Iceberry Technology</h1><p class="muted">Invoice ${escapeHtml(invoice.invoice_number)}</p><p>Issue date: ${escapeHtml(invoice.issue_date)} · Due date: ${escapeHtml(invoice.due_date)}</p><table class="items"><thead><tr><th>Description</th><th>Quantity</th><th>Unit price</th><th>Total</th></tr></thead><tbody>${invoice.items.map((item) => `<tr><td>${escapeHtml(item.description)}</td><td>${escapeHtml(item.quantity)}</td><td>${formatCurrency(item.unit_price, invoice.currency)}</td><td>${formatCurrency(item.quantity * item.unit_price, invoice.currency)}</td></tr>`).join("")}</tbody></table><p>Subtotal: ${formatCurrency(invoice.subtotal, invoice.currency)}</p><p>Tax: ${formatCurrency(invoice.tax_amount, invoice.currency)}</p><p class="total">Total: ${formatCurrency(invoice.total, invoice.currency)}</p><p>Paid to date: ${formatCurrency(invoice.paid_amount, invoice.currency)}</p><p class="muted">Payment status: ${escapeHtml(invoice.status)}. Payments are shown as paid only after provider confirmation.</p><button onclick="window.print()">Print / Save as PDF</button></body></html>`;
  popup.document.open();
  popup.document.write(content);
  popup.document.close();
  popup.onload = () => popup.print();
}

function renderCustomerSupport(tickets) {
  workspace.innerHTML = `
    <section class="portal-panel"><h2>Create a support ticket</h2>
      <form class="portal-form" id="ticket-form"><label>Subject<input name="subject" maxlength="180" required /></label><label>Describe the issue<textarea name="message" minlength="10" maxlength="8000" required></textarea></label><label>Attachment (optional, max 5 MB)<input name="attachment" type="file" accept=".pdf,.png,.jpg,.jpeg,.webp,.txt" /></label><button class="button button-primary" type="submit">Create ticket <span>→</span></button><div class="form-feedback" aria-live="polite"></div></form>
    </section>
    <section class="portal-panel"><h2>Your support conversations</h2>
      ${
        tickets.length
          ? `<div class="portal-card-grid">${tickets
              .map(
                (ticket) => `
        <article class="ticket-card"><div class="portal-toolbar"><h3>#${Number(ticket.id)} · ${escapeHtml(ticket.subject)}</h3><span class="status-pill">${escapeHtml(ticket.status.replaceAll("_", " "))}</span></div>
          <p>Priority: ${escapeHtml(ticket.priority)} · Updated ${escapeHtml(ticket.updated_at)}</p>
          ${(ticket.replies || []).map((reply) => `<p class="ticket-reply">${escapeHtml(reply.message)}${reply.upload_id ? `<br /><a href="/api/files/${Number(reply.upload_id)}">Download attachment</a>` : ""}<small>${escapeHtml(reply.created_at)}</small></p>`).join("")}
              <form class="ticket-reply-form" data-ticket="${Number(ticket.id)}"><label>Reply<textarea name="message" required minlength="2" maxlength="8000"></textarea></label><label>Attachment (optional, max 5 MB)<input name="attachment" type="file" accept=".pdf,.png,.jpg,.jpeg,.webp,.txt" /></label><button class="portal-button" type="submit">Send reply</button></form>
        </article>`,
              )
              .join("")}</div>`
          : '<div class="portal-empty">No support tickets yet.</div>'
      }
    </section>
  `;
  workspace
    .querySelector("#ticket-form")
    .addEventListener("submit", async (event) => {
      event.preventDefault();
      const form = event.currentTarget;
      if (!form.reportValidity()) return;
      try {
        await api.request("tickets", {
          method: "POST",
          body: new FormData(form),
        });
        showToast("Support ticket created.");
        await loadSection("support");
      } catch (error) {
        form.querySelector(".form-feedback").textContent = error.message;
      }
    });
  workspace.querySelectorAll(".ticket-reply-form").forEach((form) => {
    form.addEventListener("submit", async (event) => {
      event.preventDefault();
      if (!form.reportValidity()) return;
      try {
        await api.request(`tickets/${form.dataset.ticket}/replies`, {
          method: "POST",
          body: new FormData(form),
        });
        showToast("Reply sent.");
        await loadSection("support");
      } catch (error) {
        showToast(error.message);
      }
    });
  });
}

function renderProfile() {
  workspace.innerHTML = `
    <section class="portal-panel"><h2>Personal details</h2><form class="portal-form" id="profile-form">
      <label>Full name<input name="full_name" value="${escapeHtml(currentUser.full_name)}" maxlength="120" required /></label>
      <label>Email address<input value="${escapeHtml(currentUser.email)}" disabled /></label>
      <label>Phone<input name="phone" value="${escapeHtml(currentUser.phone)}" maxlength="32" /></label>
      <button class="button button-primary" type="submit">Save profile <span>→</span></button>
    </form></section>
    <section class="portal-panel"><h2>Change password</h2><form class="portal-form" id="password-form">
      <label>Current password<input name="current_password" type="password" autocomplete="current-password" required /></label>
      <label>New password (at least 12 characters)<input name="new_password" type="password" minlength="12" autocomplete="new-password" required /></label>
      <button class="button button-primary" type="submit">Update password <span>→</span></button>
    </form></section>
  `;
  workspace
    .querySelector("#profile-form")
    .addEventListener("submit", async (event) => {
      event.preventDefault();
      const form = event.currentTarget;
      try {
        const result = await api.request("profile", {
          method: "PATCH",
          body: Object.fromEntries(new FormData(form)),
        });
        currentUser = result.user;
        document.querySelector("#user-name").textContent =
          currentUser.full_name;
        showToast("Profile saved.");
      } catch (error) {
        showToast(error.message);
      }
    });
  workspace
    .querySelector("#password-form")
    .addEventListener("submit", async (event) => {
      event.preventDefault();
      const form = event.currentTarget;
      try {
        await api.request("password/change", {
          method: "POST",
          body: Object.fromEntries(new FormData(form)),
        });
        form.reset();
        showToast("Password updated.");
      } catch (error) {
        showToast(error.message);
      }
    });
}

async function refreshNotificationCount() {
  try {
    const { items } = await api.request("notifications");
    const unread = items.filter((item) => !item.read_at).length;
    document.querySelector("#notification-count").textContent = unread
      ? `(${unread})`
      : "";
  } catch {
    // The active page still works if notifications cannot be refreshed.
  }
}

async function showNotifications() {
  const dialog = document.querySelector("#notifications-dialog");
  const list = document.querySelector("#notifications-list");
  list.innerHTML = '<div class="portal-loading">Loading notifications…</div>';
  dialog.showModal();
  try {
    const { items } = await api.request("notifications");
    list.innerHTML = items.length
      ? items
          .map(
            (item) => `
      <article class="notification-item"><b>${escapeHtml(item.title)}</b><p>${escapeHtml(item.message)}</p><small>${escapeHtml(item.created_at)} ${item.read_at ? "· Read" : "· New"}</small>${item.read_at ? "" : `<button class="portal-button" type="button" data-mark-notification="${Number(item.id)}">Mark read</button>`}</article>
    `,
          )
          .join("")
      : '<div class="portal-empty">No notifications yet.</div>';
  } catch (error) {
    list.innerHTML = `<div class="portal-empty">${escapeHtml(error.message)}</div>`;
  }
}

function renderRecordDialog(resource, id) {
  return api.request(`admin/${resource}`).then(({ items }) => {
    const record = items.find(
      (item) => Number(item.id ?? item.customer_id) === Number(id),
    );
    if (!record) throw new Error("Record not found.");
    openRecordDialog(resource, record);
  });
}

function openSettingDialog(key, value) {
  recordContext = { resource: "settings", id: key, mode: "edit" };
  document.querySelector("#record-title").textContent =
    `Edit ${key.replaceAll("_", " ")}`;
  recordForm.innerHTML = `<label>Value<input name="value" value="${escapeHtml(value)}" maxlength="500" required /></label><div class="record-error" id="record-error"></div><button class="button button-primary" type="submit">Save setting</button>`;
  recordDialog.showModal();
}

function openTicketDialog(id) {
  api
    .request("admin/tickets")
    .then(({ items }) => {
      const ticket = items.find((item) => Number(item.id) === Number(id));
      if (!ticket) throw new Error("Ticket not found.");
      recordContext = { resource: "tickets", id: ticket.id, mode: "edit" };
      document.querySelector("#record-title").textContent =
        `Ticket #${ticket.id}: ${ticket.subject}`;
      recordForm.innerHTML = `
      <p class="job-empty">Customer: ${escapeHtml(ticket.customer_name)} · ${escapeHtml(ticket.customer_email)}</p>
      ${inputMarkup(fieldDefinitions.tickets[0], ticket.status)}
      ${inputMarkup(fieldDefinitions.tickets[1], ticket.priority)}
      ${inputMarkup(fieldDefinitions.tickets[2], ticket.assigned_to)}
      <label>Reply to customer<textarea name="reply" maxlength="8000"></textarea></label>
      <div class="record-error" id="record-error"></div><button class="button button-primary" type="submit">Save and send reply</button>
    `;
      recordDialog.showModal();
    })
    .catch((error) => showToast(error.message));
}

function openProjectUpdate(id) {
  recordContext = {
    resource: "project-update",
    id: Number(id),
    mode: "create",
  };
  document.querySelector("#record-title").textContent = "Post project update";
  recordForm.innerHTML = `
    <label>Update<textarea name="message" minlength="2" maxlength="8000" required></textarea></label>
    <div class="record-error" id="record-error"></div>
    <button class="button button-primary" type="submit">Post update</button>
  `;
  recordDialog.showModal();
}

recordForm.addEventListener("submit", async (event) => {
  if (recordContext?.resource === "project-update") {
    event.preventDefault();
    const form = event.currentTarget;
    if (!form.reportValidity()) return;
    const submit = form.querySelector('[type="submit"]');
    submit.disabled = true;
    try {
      await api.request(`admin/projects/${recordContext.id}/updates`, {
        method: "POST",
        body: Object.fromEntries(new FormData(form)),
      });
      recordDialog.close();
      showToast("Project update posted.");
      await loadSection("projects");
    } catch (error) {
      document.querySelector("#record-error").textContent = error.message;
    } finally {
      submit.disabled = false;
    }
    return;
  }
  if (recordContext?.resource === "settings") {
    event.preventDefault();
    const value = new FormData(recordForm).get("value");
    try {
      await api.request(`admin/settings/${recordContext.id}`, {
        method: "PATCH",
        body: { value },
      });
      recordDialog.close();
      showToast("Setting updated.");
      await loadSection("settings");
    } catch (error) {
      document.querySelector("#record-error").textContent = error.message;
    }
    return;
  }
  if (
    recordContext?.resource === "tickets" &&
    recordForm.querySelector('[name="reply"]')
  ) {
    event.preventDefault();
    const values = Object.fromEntries(new FormData(recordForm));
    const reply = values.reply;
    delete values.reply;
    try {
      await api.request(`admin/tickets/${recordContext.id}`, {
        method: "PATCH",
        body: values,
      });
      if (reply.trim())
        await api.request(`tickets/${recordContext.id}/replies`, {
          method: "POST",
          body: { message: reply },
        });
      recordDialog.close();
      showToast("Ticket updated.");
      await loadSection("tickets");
    } catch (error) {
      document.querySelector("#record-error").textContent = error.message;
    }
    return;
  }
  saveRecord(event);
});

document.addEventListener("click", async (event) => {
  const addInvoiceLine = event.target.closest("[data-add-invoice-line]");
  if (addInvoiceLine) {
    const lines = recordForm.querySelectorAll(".invoice-line");
    if (lines.length >= 100) {
      showToast("An invoice can have up to 100 line items.");
      return;
    }
    const nextIndex =
      Math.max(...[...lines].map((line) => Number(line.dataset.line)), -1) + 1;
    document
      .querySelector("#invoice-lines")
      .insertAdjacentHTML(
        "beforeend",
        invoiceItemMarkup(
          { description: "", quantity: 1, unit_price: "" },
          nextIndex,
        ),
      );
    return;
  }
  const removeInvoiceLine = event.target.closest("[data-remove-invoice-line]");
  if (removeInvoiceLine) {
    if (recordForm.querySelectorAll(".invoice-line").length <= 1) {
      showToast("An invoice needs at least one line item.");
      return;
    }
    removeInvoiceLine.closest(".invoice-line").remove();
    return;
  }
  const nav = event.target.closest("[data-nav]");
  if (nav) {
    await loadSection(nav.dataset.nav);
    return;
  }
  const create = event.target.closest("[data-new]");
  if (create) {
    openRecordDialog(create.dataset.new);
    return;
  }
  const edit = event.target.closest("[data-edit]");
  if (edit) {
    try {
      await renderRecordDialog(edit.dataset.edit, edit.dataset.id);
    } catch (error) {
      showToast(error.message);
    }
    return;
  }
  const setting = event.target.closest("[data-edit-setting]");
  if (setting) {
    openSettingDialog(setting.dataset.editSetting, setting.dataset.value);
    return;
  }
  const ticket = event.target.closest("[data-ticket-manage]");
  if (ticket) {
    openTicketDialog(ticket.dataset.ticketManage);
    return;
  }
  const projectUpdate = event.target.closest("[data-project-update]");
  if (projectUpdate) {
    openProjectUpdate(projectUpdate.dataset.projectUpdate);
    return;
  }
  const photoUpload = event.target.closest("[data-upload-photo]");
  if (photoUpload) {
    const input = document.createElement("input");
    input.type = "file";
    input.accept = ".jpg,.jpeg,.png,.webp";
    input.addEventListener(
      "change",
      async () => {
        if (!input.files?.[0]) return;
        const formData = new FormData();
        formData.append("photo", input.files[0]);
        try {
          await api.request(
            `admin/employees/${photoUpload.dataset.uploadPhoto}/photo`,
            { method: "POST", body: formData },
          );
          showToast("Team photo uploaded.");
          await loadSection(currentSection);
        } catch (error) {
          showToast(error.message);
        }
      },
      { once: true },
    );
    input.click();
    return;
  }
  const remove = event.target.closest("[data-delete]");
  if (remove) {
    if (!window.confirm("Delete this record? This action cannot be undone."))
      return;
    try {
      await api.request(`admin/${remove.dataset.delete}/${remove.dataset.id}`, {
        method: "DELETE",
      });
      showToast("Record deleted.");
      await loadSection(currentSection);
    } catch (error) {
      showToast(error.message);
    }
    return;
  }
  const viewMessage = event.target.closest("[data-view-message]");
  if (viewMessage) {
    try {
      const { items } = await api.request("admin/contact-messages");
      const message = items.find(
        (item) => Number(item.id) === Number(viewMessage.dataset.viewMessage),
      );
      if (!message) throw new Error("Message not found.");
      document.querySelector("#message-content").innerHTML = `
        <p><b>From:</b> ${escapeHtml(message.full_name)} &lt;<a href="mailto:${escapeHtml(message.email)}">${escapeHtml(message.email)}</a>&gt;</p>
        <p><b>Phone:</b> ${escapeHtml(message.phone || "Not provided")}</p>
        <p><b>Subject:</b> ${escapeHtml(message.subject)}</p>
        <div class="message-body">${escapeHtml(message.message)}</div>
        <p><a class="portal-button" href="mailto:${escapeHtml(message.email)}?subject=${encodeURIComponent(`Re: ${message.subject}`)}">Reply by email</a></p>`;
      document.querySelector("#message-dialog").showModal();
    } catch (error) {
      showToast(error.message);
    }
    return;
  }
  const markRead = event.target.closest("[data-mark-read]");
  if (markRead) {
    try {
      await api.request(`admin/contact-messages/${markRead.dataset.markRead}`, {
        method: "PATCH",
        body: { read_at: true },
      });
      showToast("Message marked read.");
      await loadSection(currentSection);
    } catch (error) {
      showToast(error.message);
    }
    return;
  }
  const markNotification = event.target.closest("[data-mark-notification]");
  if (markNotification) {
    try {
      await api.request(
        `notifications/${markNotification.dataset.markNotification}`,
        { method: "PATCH", body: {} },
      );
      await showNotifications();
      await refreshNotificationCount();
    } catch (error) {
      showToast(error.message);
    }
  }
});

workspace.addEventListener("input", (event) => {
  if (!event.target.matches(".module-search")) return;
  const query = event.target.value.trim().toLowerCase();
  workspace.querySelectorAll("tbody tr").forEach((row) => {
    row.hidden = !row.dataset.searchable.toLowerCase().includes(query);
  });
});

document.querySelector("#logout-button").addEventListener("click", async () => {
  try {
    await api.request("logout", { method: "POST", body: {} });
  } catch (error) {
    showToast(error.message);
  } finally {
    api.setCsrf("");
    currentUser = null;
    currentSection = "overview";
    portalApp.hidden = true;
    authView.hidden = false;
    document.querySelector("#logout-button").hidden = true;
    document.querySelector("#notifications-button").hidden = true;
    switchAuth("login");
    history.replaceState(null, "", "/portal.html");
  }
});

document
  .querySelector("#notifications-button")
  .addEventListener("click", showNotifications);
document
  .querySelector("#notifications-dialog")
  .addEventListener("click", (event) => {
    if (event.target === event.currentTarget) event.currentTarget.close();
  });
document.querySelector("#record-dialog").addEventListener("click", (event) => {
  if (event.target === event.currentTarget) event.currentTarget.close();
});

const resetToken = new URLSearchParams(location.search).get("token");
if (resetToken) switchAuth("reset");

api
  .request("me")
  .then(({ user }) => {
    if (user) {
      currentUser = user;
      showPortal();
    } else {
      authView.hidden = false;
    }
  })
  .catch(() => {
    authView.hidden = false;
  });
