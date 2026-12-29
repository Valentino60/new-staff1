export const config = {
  api: {
    bodyParser: false,
  },
};

const MAX_BODY_BYTES = 7 * 1024 * 1024;
const FORWARDED_REQUEST_HEADERS = [
  "accept",
  "content-type",
  "cookie",
  "user-agent",
  "x-csrf-token",
  "x-requested-with",
];
const FORWARDED_RESPONSE_HEADERS = [
  "cache-control",
  "content-disposition",
  "content-length",
  "content-type",
  "x-content-type-options",
  "x-frame-options",
  "referrer-policy",
];

async function readBody(request) {
  const chunks = [];
  let total = 0;
  for await (const chunk of request) {
    total += chunk.length;
    if (total > MAX_BODY_BYTES) {
      const error = new Error("Request body is too large.");
      error.statusCode = 413;
      throw error;
    }
    chunks.push(chunk);
  }
  return Buffer.concat(chunks);
}

export default async function handler(request, response) {
  const origin = process.env.API_ORIGIN;
  if (!origin) {
    response
      .status(503)
      .json({ error: "API_ORIGIN is not configured in Vercel." });
    return;
  }

  let target;
  try {
    const parsedOrigin = new URL(origin);
    if (
      parsedOrigin.protocol !== "https:" &&
      process.env.NODE_ENV === "production"
    ) {
      response
        .status(500)
        .json({ error: "API_ORIGIN must use HTTPS in production." });
      return;
    }
    target = new URL(request.url, parsedOrigin);
    if (
      target.origin !== parsedOrigin.origin ||
      !target.pathname.startsWith("/api/")
    ) {
      response.status(400).json({ error: "Invalid API route." });
      return;
    }
  } catch {
    response.status(500).json({ error: "API_ORIGIN must be a valid URL." });
    return;
  }

  try {
    const headers = new Headers();
    for (const name of FORWARDED_REQUEST_HEADERS) {
      const value = request.headers[name];
      if (value)
        headers.set(name, Array.isArray(value) ? value.join(", ") : value);
    }
    const body = ["GET", "HEAD"].includes(request.method)
      ? undefined
      : await readBody(request);
    const upstream = await fetch(target, {
      method: request.method,
      headers,
      body,
      redirect: "manual",
      signal: AbortSignal.timeout(25_000),
    });

    response.status(upstream.status);
    for (const name of FORWARDED_RESPONSE_HEADERS) {
      const value = upstream.headers.get(name);
      if (value) response.setHeader(name, value);
    }
    const cookies = upstream.headers.getSetCookie?.() ?? [];
    if (cookies.length) response.setHeader("set-cookie", cookies);
    const data = Buffer.from(await upstream.arrayBuffer());
    response.end(data);
  } catch (error) {
    const status = Number.isInteger(error.statusCode) ? error.statusCode : 502;
    response.status(status).json({
      error:
        status === 413
          ? error.message
          : "The application server could not be reached.",
    });
  }
}
