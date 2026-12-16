#!/bin/sh
# GM-Befehl per SOAP an den Worldserver (Zugangsdaten aus dem Dashboard-Container): werkzeuge/soap.sh "server info"
cd "$(dirname "$0")/.." || exit 1   # compose-Projekt dieses Repos (Live oder Staging)
CMD_B64=$(printf "%s" "$1" | base64 -w0)
docker compose exec -T -e CMD_B64="$CMD_B64" dashboard node - <<"JS"
const http = require("http");
const cmd = Buffer.from(process.env.CMD_B64, "base64").toString("utf8").replace(/&/g,"&amp;").replace(/</g,"&lt;");
const body = `<?xml version="1.0" encoding="utf-8"?><SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/" xmlns:ns1="urn:AC"><SOAP-ENV:Body><ns1:executeCommand><command>${cmd}</command></ns1:executeCommand></SOAP-ENV:Body></SOAP-ENV:Envelope>`;
const req = http.request({ host: process.env.SOAP_HOST, port: process.env.SOAP_PORT, method: "POST", path: "/",
  auth: process.env.SOAP_USER + ":" + process.env.SOAP_PASS, headers: { "Content-Type": "text/xml" } }, res => {
  let d = ""; res.on("data", c => d += c); res.on("end", () => {
    const m = d.match(/<result>([\s\S]*?)<\/result>/) || d.match(/<faultstring>([\s\S]*?)<\/faultstring>/);
    console.log((m ? m[1] : d).replace(/&#xD;/g,"").replace(/&lt;/g,"<").replace(/&gt;/g,">").replace(/&amp;/g,"&").trim());
  });
});
req.on("error", e => console.log("SOAP-Fehler: " + e.message));
req.end(body);
JS
