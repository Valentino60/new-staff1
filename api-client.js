(() => {
  let csrfToken = "";

  async function responseJson(response) {
    let data;
    try {
      data = await response.json();
    } catch {
      throw new Error("The server returned an unreadable response.");
    }
    if (!response.ok)
      throw new Error(data.error || `Request failed (${response.status}).`);
    if (data.csrf) csrfToken = data.csrf;
    return data;
  }

  async function ensureCsrf() {
    if (csrfToken) return;
    const response = await fetch("/api/csrf", { credentials: "same-origin" });
    const data = await responseJson(response);
    csrfToken = data.csrf;
  }

  async function request(path, options = {}) {
    const method = (options.method || "GET").toUpperCase();
    const headers = new Headers(options.headers || {});
    if (options.body instanceof FormData) {
      // The browser supplies the multipart boundary.
    } else if (options.body !== undefined) {
      headers.set("Content-Type", "application/json");
      options = { ...options, body: JSON.stringify(options.body) };
    }
    if (!["GET", "HEAD", "OPTIONS"].includes(method)) {
      await ensureCsrf();
      headers.set("X-CSRF-Token", csrfToken);
    }
    const response = await fetch(
      path.startsWith("/api/") ? path : `/api/${path.replace(/^\/+/, "")}`,
      {
        ...options,
        method,
        headers,
        credentials: "same-origin",
      },
    );
    return responseJson(response);
  }

  window.IceberryAPI = {
    request,
    setCsrf(token) {
      csrfToken = token || "";
    },
  };
})();
