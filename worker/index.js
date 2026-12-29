// Public address of the site. The server's own address is private and only answers
// requests with PORT_TOKEN, so the two headers below cannot come from a visitor.
const page = `<!doctype html><html lang="id"><meta charset="utf-8"><meta name="viewport" content="width=device-width">
<title>Autentik</title><body style="font:18px/1.6 system-ui;max-width:32rem;margin:20vh auto;padding:0 1.5rem">
<h1 style="font-size:1.6rem">Situs sedang beristirahat</h1>
<p>Server demo ini gratis dan kadang berhenti sebentar. Data Anda aman. Coba buka lagi beberapa menit lagi.</p>
<p lang="en">This free demo server is taking a short break. Please try again in a few minutes.</p></body></html>`;

export default {
  async fetch(request, env) {
    const url = new URL(request.url);
    const headers = new Headers(request.headers);
    headers.set("Authorization", `Bearer ${env.PORT_TOKEN}`);
    headers.set("X-Visitor-IP", request.headers.get("CF-Connecting-IP") ?? "");
    headers.set("X-Public-Host", url.host);

    let response;
    try {
      const forwarded = new Request(env.SERVER + url.pathname + url.search, request);
      response = await fetch(new Request(forwarded, { headers, redirect: "manual" }));
    } catch {
      response = null;
    }

    // Every answer of the site itself has this header. Without it the server is paused or starting.
    if (response?.headers.has("Content-Security-Policy")) return response;
    return new Response(page, {
      status: 503,
      headers: { "Content-Type": "text/html; charset=utf-8", "Cache-Control": "no-store", "Retry-After": "300" },
    });
  },
};
