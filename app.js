const menuToggle = document.querySelector(".menu-toggle");
const navLinks = document.querySelector(".nav-links");
const themeToggle = document.querySelector(".theme-toggle");
const serviceSearch = document.querySelector("#service-search");
const serviceCards = [...document.querySelectorAll(".service-card")];
const serviceCount = document.querySelector("#service-count");
const emptySearch = document.querySelector("#empty-search");
const dialog = document.querySelector("#detail-dialog");
const dialogTitle = document.querySelector("#dialog-title");
const dialogDescription = document.querySelector("#dialog-description");
const toast = document.querySelector("#toast");
const contactForm = document.querySelector("#contact-form");
const formFeedback = document.querySelector("#form-feedback");
const applicationForm = document.querySelector("#application-form");
const applicationFeedback = document.querySelector("#application-feedback");
const jobList = document.querySelector("#job-list");
const vacancySelect = document.querySelector("#vacancy-select");

const serviceDescriptions = {
  "Website development":
    "Responsive websites that introduce your business, represent your brand, and help customers connect.",
  "Mobile application development":
    "Useful mobile apps designed around your customers and your team's everyday needs.",
  "Business automation":
    "Connect systems and automate repetitive tasks, giving your team more time for meaningful work.",
  "Point of sale systems":
    "Streamline in-person sales, payments, and reporting with a point-of-sale solution for your business.",
  "Cybersecurity services":
    "Practical security reviews, safer systems, and guidance to help protect your organization and its data.",
  "Consulting, design & support":
    "Friendly IT advice, user-focused design, security guidance, and ongoing technical support from a real person.",
  "Web application development":
    "Interactive web apps and portals that help customers and teams get things done online.",
  "Software development":
    "Purpose-built software that addresses your requirements and grows with your organization.",
  "School management systems":
    "Tools for school administration, class information, student records, and communication.",
  "Hospital management systems":
    "Coordinate patient information and administrative workflows with a system tailored to your care setting.",
  "Inventory management systems":
    "Keep track of stock, movement, and replenishment with clear inventory tools.",
  "E-commerce development":
    "Online shopping experiences that help customers discover, choose, and purchase your products.",
  "Database design & management":
    "Reliable data structures, migrations, and maintenance planned for accurate, useful information.",
  "Networking & infrastructure":
    "Plan and improve the network and infrastructure your people rely on every day.",
  "Cloud computing solutions":
    "Choose and configure cloud services for secure access, dependable hosting, and growth.",
  "UI/UX design":
    "Research and design clearer interfaces that are easy to understand and use.",
  "System maintenance & support":
    "Keep systems current and get practical technical support when questions or issues arise.",
  "Digital transformation":
    "Plan practical steps to modernize processes and make technology work better across your organization.",
  "IT consultancy":
    "Get straightforward technology advice based on your goals, budget, and current systems.",
};

const projectDescriptions = {
  "Fieldnote — a thoughtful little shop":
    "A demonstration e-commerce concept exploring a calm, accessible shopping experience for a fictional small business. This is a concept project—not a client engagement or completed customer work.",
  "Northstar — school workspace":
    "A demonstration school workspace concept showing how schedules, assignments, and progress could come together. This is a concept project—not a real school's system.",
  "Wellnest — care made clearer":
    "A demonstration healthcare service concept focused on approachable information and easier ways to find care. This is a concept project—not a healthcare provider.",
};

let toastTimer;

function showToast(message) {
  toast.textContent = message;
  toast.classList.add("show");
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => toast.classList.remove("show"), 3200);
}

function openDialog(title, description, icon = "✳") {
  dialogTitle.textContent = title;
  dialogDescription.textContent = description;
  document.querySelector("#dialog-icon").textContent = icon;
  dialog.showModal();
}

menuToggle.addEventListener("click", () => {
  const isOpen = menuToggle.getAttribute("aria-expanded") === "true";
  menuToggle.setAttribute("aria-expanded", String(!isOpen));
  menuToggle.setAttribute("aria-label", isOpen ? "Open menu" : "Close menu");
  navLinks.classList.toggle("open", !isOpen);
});

navLinks.addEventListener("click", (event) => {
  if (event.target.closest("a")) {
    navLinks.classList.remove("open");
    menuToggle.setAttribute("aria-expanded", "false");
    menuToggle.setAttribute("aria-label", "Open menu");
  }
});

const savedTheme = localStorage.getItem("iceberry-theme");
if (savedTheme === "dark") document.body.classList.add("dark");
themeToggle.setAttribute(
  "aria-label",
  document.body.classList.contains("dark")
    ? "Switch to light theme"
    : "Switch to dark theme",
);

themeToggle.addEventListener("click", () => {
  const dark = document.body.classList.toggle("dark");
  localStorage.setItem("iceberry-theme", dark ? "dark" : "light");
  themeToggle.setAttribute(
    "aria-label",
    dark ? "Switch to light theme" : "Switch to dark theme",
  );
  showToast(`${dark ? "Dark" : "Light"} theme enabled`);
});

function filterServices() {
  const query = serviceSearch.value.trim().toLowerCase();
  let visibleCount = 0;
  serviceCards.forEach((card) => {
    const matches =
      !query ||
      `${card.dataset.search} ${card.textContent}`
        .toLowerCase()
        .includes(query);
    card.hidden = !matches;
    if (matches) visibleCount += 1;
  });
  serviceCount.textContent = query
    ? `${visibleCount} ${visibleCount === 1 ? "service" : "services"} found`
    : `${serviceCards.length} services`;
  emptySearch.hidden = visibleCount > 0;
}

serviceSearch.addEventListener("input", filterServices);
filterServices();

document.querySelectorAll(".service-detail").forEach((button) => {
  button.addEventListener("click", () => {
    const service = button.dataset.service;
    openDialog(service, serviceDescriptions[service]);
  });
});

document.querySelectorAll(".work-open").forEach((button) => {
  button.addEventListener("click", () => {
    const project = button.dataset.project;
    openDialog(project, projectDescriptions[project], "↗");
  });
});

document.addEventListener("click", (event) => {
  const button = event.target.closest(".article-open");
  if (button) {
    openDialog(
      button.dataset.article,
      button.dataset.body ||
        "This article is being prepared. Please contact the team if you have a question.",
      "✦",
    );
  }
  const projectButton = event.target.closest("[data-public-project]");
  if (projectButton) {
    openDialog(
      projectButton.dataset.title,
      projectButton.dataset.description,
      "↗",
    );
  }
});

dialog
  .querySelector(".dialog-cta")
  .addEventListener("click", () => dialog.close());
dialog.addEventListener("click", (event) => {
  if (event.target === dialog) dialog.close();
});

contactForm.addEventListener("submit", async (event) => {
  event.preventDefault();
  if (!contactForm.reportValidity()) return;

  const submitButton = contactForm.querySelector('[type="submit"]');
  submitButton.disabled = true;
  formFeedback.textContent = "Sending your note…";
  formFeedback.classList.remove("error");
  const fields = Object.fromEntries(new FormData(contactForm));
  try {
    const result = await window.IceberryAPI.request("contact", {
      method: "POST",
      body: {
        full_name: fields.name,
        email: fields.email,
        phone: fields.phone,
        subject: fields.topic,
        message: fields.message,
      },
    });
    formFeedback.textContent = result.message;
    contactForm.reset();
    showToast("Message sent");
  } catch (error) {
    formFeedback.textContent = error.message;
    formFeedback.classList.add("error");
  } finally {
    submitButton.disabled = false;
  }
});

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

async function loadCareers() {
  try {
    const { items } = await window.IceberryAPI.request("jobs");
    if (!items.length) {
      jobList.innerHTML =
        '<p class="job-empty">There are no advertised openings right now. You can still send a general application.</p>';
      return;
    }
    jobList.innerHTML = items
      .map(
        (job) => `
      <article class="job-card">
        <div><h3>${escapeHtml(job.title)}</h3><p>${escapeHtml(job.location || "Location discussed")} · ${escapeHtml(job.employment_type || "Opportunity")}</p></div>
        <button class="job-apply" type="button" data-vacancy="${Number(job.id)}">Apply →</button>
      </article>
    `,
      )
      .join("");
    vacancySelect.innerHTML =
      '<option value="">General application</option>' +
      items
        .map(
          (job) =>
            `<option value="${Number(job.id)}">${escapeHtml(job.title)}</option>`,
        )
        .join("");
    jobList.querySelectorAll(".job-apply").forEach((button) => {
      button.addEventListener("click", () => {
        vacancySelect.value = button.dataset.vacancy;
        applicationForm.scrollIntoView({ behavior: "smooth", block: "center" });
        applicationForm
          .querySelector('[name="full_name"]')
          .focus({ preventScroll: true });
      });
    });
  } catch (error) {
    jobList.innerHTML = `<p class="job-empty">${escapeHtml(error.message)} Please try again later.</p>`;
  }
}

applicationForm.addEventListener("submit", async (event) => {
  event.preventDefault();
  if (!applicationForm.reportValidity()) return;
  const button = applicationForm.querySelector('[type="submit"]');
  button.disabled = true;
  applicationFeedback.textContent = "Submitting application…";
  try {
    const result = await window.IceberryAPI.request("applications", {
      method: "POST",
      body: new FormData(applicationForm),
    });
    applicationFeedback.textContent = result.message;
    applicationForm.reset();
  } catch (error) {
    applicationFeedback.textContent = error.message;
  } finally {
    button.disabled = false;
  }
});

loadCareers();

const slugify = (value) =>
  String(value)
    .toLowerCase()
    .replace(/&/g, "")
    .replace(/[^a-z0-9]+/g, "-")
    .replace(/^-|-$/g, "");
const serviceSlugAliases = {
  "pos-systems": "point-of-sale-systems",
  "ecommerce-development": "e-commerce-development",
};
window.IceberryAPI.request("services")
  .then(({ items }) => {
    items.forEach((service) => {
      const wantedSlug = serviceSlugAliases[service.slug] || service.slug;
      const button = [...document.querySelectorAll(".service-detail")].find(
        (item) => slugify(item.dataset.service) === wantedSlug,
      );
      if (!button) return;
      const card = button.closest(".service-card");
      card.querySelector("h3").textContent = service.title;
      card.querySelector("p").textContent = service.description;
      button.dataset.service = service.title;
      card.dataset.search = `${card.dataset.search} ${service.title} ${service.description}`;
      serviceDescriptions[service.title] = service.description;
    });
  })
  .catch(() => {});

async function loadPublishedContent() {
  try {
    const { items } = await window.IceberryAPI.request("blog");
    if (!items.length) return;
    const insightGrid = document.querySelector(".insight-grid");
    insightGrid.innerHTML = items
      .map(
        (article, index) => `
      <article class="insight-card reveal is-visible">
        <div class="insight-art insight-${["one", "two", "three"][index % 3]}"><span>ICEBERRY INSIGHTS</span><b>↗</b><div class="insight-shape">${["✳", "⌘", "✦"][index % 3]}</div></div>
        <div class="insight-meta">PUBLISHED ${escapeHtml(article.published_at || "")}</div>
        <h3>${escapeHtml(article.title)}</h3>
        <p>${escapeHtml(article.excerpt)}</p>
        <button class="article-open" type="button" data-article="${escapeHtml(article.title)}" data-body="${escapeHtml(article.body)}">Read article <span>→</span></button>
      </article>
    `,
      )
      .join("");
  } catch {
    // Keep the educational article previews available if the API is temporarily unavailable.
  }
}

async function loadPublishedProjects() {
  try {
    const { items } = await window.IceberryAPI.request("projects");
    const grid = document.querySelector(".work-grid");
    items.forEach((project) => {
      const card = document.createElement("article");
      card.className = "work-card reveal is-visible";
      const label = Number(project.is_demo)
        ? "DEMONSTRATION PROJECT"
        : "COMPLETED PROJECT";
      card.innerHTML = `
        <div class="work-art public-project-art">
          <div class="public-project-art-copy"><span>${escapeHtml(project.category || "ICEBERRY PROJECT")}</span><b>${escapeHtml(project.title)}</b><small>${escapeHtml(project.technologies || "")}</small></div>
          <span class="demo-label">${label}</span>
        </div>
        <div class="work-meta"><div><h3>${escapeHtml(project.title)}</h3><p>${escapeHtml(project.category || "Project")}</p></div><button class="work-open" type="button" aria-label="View ${escapeHtml(project.title)}" data-public-project data-title="${escapeHtml(project.title)}" data-description="${escapeHtml(project.description)}">↗</button></div>
      `;
      grid.append(card);
    });
  } catch {
    // Keep the clearly-labelled demonstration projects on the page.
  }
}

async function loadCompanySettings() {
  try {
    const { settings } = await window.IceberryAPI.request("settings");
    const email = settings.company_email;
    if (email) {
      document.querySelectorAll('a[href^="mailto:"]').forEach((link) => {
        link.href = `mailto:${email}`;
        if (link.textContent.includes("@"))
          link.textContent = link.textContent.replace(
            /[\w.+-]+@[\w.-]+\.[A-Za-z]{2,}/,
            email,
          );
      });
    }
    if (settings.whatsapp_number) {
      const number = settings.whatsapp_number.replace(/\D/g, "");
      const international = number.startsWith("0")
        ? `254${number.slice(1)}`
        : number;
      document.querySelectorAll('a[href*="wa.me/"]').forEach((link) => {
        link.href = `https://wa.me/${international}?text=Hello%20Iceberry%20Technology`;
      });
      const whatsapp = document.querySelector(".whatsapp-link");
      if (whatsapp)
        whatsapp.innerHTML = `<span>◉</span> WhatsApp: ${escapeHtml(settings.whatsapp_number)}`;
    }
    if (settings.business_hours)
      document.querySelector(".contact-hours").textContent =
        settings.business_hours.toUpperCase();
    if (settings.company_name)
      document.querySelectorAll(".brand-copy").forEach((brand) => {
        brand.firstChild.textContent = settings.company_name;
      });
  } catch {
    // Keep configured contact information visible if settings are unavailable.
  }
}

loadPublishedContent();
loadPublishedProjects();
loadCompanySettings();

const teamCards = document.querySelector(".team-cards");
teamCards.innerHTML =
  '<p class="job-empty">Team profiles will appear here as Iceberry shares approved bios and photos.</p>';
window.IceberryAPI.request("team")
  .then(({ items }) => {
    if (!items.length) return;
    teamCards.innerHTML = items
      .map(
        (member) => `
    <article class="team-person">
      ${member.photo_upload_id ? `<img class="person-avatar" src="/api/team/${Number(member.id)}/photo" alt="${escapeHtml(member.full_name || "Iceberry team")}">` : `<div class="person-avatar avatar-j" aria-hidden="true">${escapeHtml(member.full_name?.slice(0, 1) || "I")}</div>`}
      <div class="person-info"><b>${escapeHtml(member.full_name || "Iceberry team")}</b><span>${escapeHtml(member.title)}</span></div>
      <i aria-hidden="true">✦</i>
    </article>
    <p class="team-bio">${escapeHtml(member.bio)}</p>
  `,
      )
      .join("");
  })
  .catch(() => {});

document.querySelector("#year").textContent = new Date().getFullYear();

const revealElements = document.querySelectorAll(".reveal");
if (
  "IntersectionObserver" in window &&
  !window.matchMedia("(prefers-reduced-motion: reduce)").matches
) {
  const observer = new IntersectionObserver(
    (entries, currentObserver) => {
      entries.forEach((entry) => {
        if (entry.isIntersecting) {
          entry.target.classList.add("is-visible");
          currentObserver.unobserve(entry.target);
        }
      });
    },
    { threshold: 0.12 },
  );
  revealElements.forEach((element) => observer.observe(element));
} else {
  revealElements.forEach((element) => element.classList.add("is-visible"));
}
