import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";

const source = readFileSync(new URL("index.js", import.meta.url));
const { default: worker } = await import("data:text/javascript;base64," + source.toString("base64"));
const env = { SERVER: "https://server.example", PORT_TOKEN: "rahasia" };

async function visit(answer, init = {}) {
  let sent;
  globalThis.fetch = async (request) => { sent = request; return answer(); };
  const response = await worker.fetch(new Request("https://autentik.example/form?a=1", init), env);
  return { sent, response };
}

test("passes the request on with the real visitor and public host", async () => {
  const { sent, response } = await visit(
    () => new Response(null, { status: 302, headers: { "Content-Security-Policy": "x", Location: "https://autentik.example/login" } }),
    { method: "POST", body: "nama=Budi", duplex: "half", headers: {
      "CF-Connecting-IP": "203.0.113.7", "X-Visitor-IP": "1.1.1.1", "X-Public-Host": "jahat.example", Authorization: "Bearer lain", Cookie: "a=b" } },
  );
  assert.equal(sent.url, "https://server.example/form?a=1");
  assert.equal(await sent.text(), "nama=Budi");
  assert.equal(sent.headers.get("X-Visitor-IP"), "203.0.113.7");
  assert.equal(sent.headers.get("X-Public-Host"), "autentik.example");
  assert.equal(sent.headers.get("Authorization"), "Bearer rahasia");
  assert.equal(sent.headers.get("Cookie"), "a=b");
  assert.equal(response.status, 302);
});

test("explains a paused or unreachable server", async () => {
  for (const answer of [() => new Response("Sandbox offline", { status: 503 }), () => { throw new Error("down"); }]) {
    const { response } = await visit(answer);
    assert.equal(response.status, 503);
    assert.match(await response.text(), /sedang beristirahat/);
  }
});

test("leaves the site's own errors alone", async () => {
  const { response } = await visit(() => new Response("galat", { status: 503, headers: { "Content-Security-Policy": "x" } }));
  assert.equal(await response.text(), "galat");
});
