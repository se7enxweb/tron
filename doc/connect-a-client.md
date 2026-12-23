# Connect a client, step by step

The shortest path from a token to a working tool call, with every command to copy. The reference for each client
(Claude Desktop, Cursor, SSH, the options of `tron.php serve`) is [clients.md](clients.md); the transport's checks
and status codes are in [http-transport.md](http-transport.md).

Placeholders: `<host>` the public host name, `<root>` the installation root, `<php>` its PHP binary, `<sa>` the
siteaccess. Every address below works for a named endpoint too: replace `/tron/mcp` by `/tron/mcp/<id>`
([endpoints.md](endpoints.md)), or add `--endpoint=<id>` to `tron.php serve`.

## 1. A token

Setup > tron > Tokens > Create (the first token of an installation is always made there), or with a token you
already hold:

```bash
TRON_TOKEN=<your token> <php> <root>/extension/tron/bin/php/tron.php token:create --siteaccess=<sa> \
    --user=<login> --name="laptop agent" --days=30 --scopes=search,node --out=$HOME/.config/tron/laptop.token
```

The token is shown once. Keep it in a file only you can read (`chmod 600`). For HTTP, switch the transport on first
([http-transport.md](http-transport.md#switching-it-on)).

## 2. The protocol by hand, with curl

tron's HTTP transport is stateless: no session id, no event stream; every POST carries one JSON-RPC message and gets
one JSON answer. After `initialize`, send the negotiated version in `MCP-Protocol-Version` on every request.

```bash
URL=https://<host>/tron/mcp
AUTH="Authorization: Bearer $(cat ~/.config/tron/laptop.token)"
H=(-H "$AUTH" -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream')

# initialize: the answer names the version, the server and its instructions
curl -s -X POST "$URL" "${H[@]}" \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"curl","version":"1"}}}' | jq .

# notifications/initialized: answered with 202 and no body
curl -s -o /dev/null -w '%{http_code}\n' -X POST "$URL" "${H[@]}" -H 'MCP-Protocol-Version: 2025-11-25' \
  -d '{"jsonrpc":"2.0","method":"notifications/initialized"}'

# tools/list: names, and the annotations (read only, destructive, idempotent, open world)
curl -s -X POST "$URL" "${H[@]}" -H 'MCP-Protocol-Version: 2025-11-25' \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/list"}' \
  | jq -r '.result.tools[] | "\(.name)\t\(.annotations.readOnlyHint)\t\(.annotations.openWorldHint)"'

# tools/call: the answer as text, and as structuredContent from 2025-06-18 on
curl -s -X POST "$URL" "${H[@]}" -H 'MCP-Protocol-Version: 2025-11-25' \
  -d '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"tron_whoami","arguments":{}}}' \
  | jq '.result.structuredContent'
```

`tron_whoami` answers with the user, the token's id and scopes, the transport and the protocol version. A 401 means
the token is missing, wrong, expired or revoked; a 403 that the user lacks `tron/use` (or a named endpoint's policy);
a 404 that HTTP is not switched on for this siteaccess, or that the named endpoint is unknown or disabled.

## 3. MCP Inspector

The Inspector is the protocol's own test client, in a browser:

```bash
npx @modelcontextprotocol/inspector
```

1. Transport type: **Streamable HTTP**. URL: `https://<host>/tron/mcp`.
2. Authentication: header name `Authorization`, value `Bearer <token>`.
3. **Connect**. The server title and instructions appear; **Tools > List Tools** shows the tools with their
   annotations and input schemas; pick one, fill in the form, **Run Tool**.

Over stdio, on the server (the Inspector starts tron itself and passes the token in the environment):

```bash
npx @modelcontextprotocol/inspector -e TRON_TOKEN="$(cat ~/.config/tron/laptop.token)" \
    -- <php> <root>/extension/tron/bin/php/tron.php serve --siteaccess=<sa>
```

## 4. Claude Code

Over HTTP:

```bash
claude mcp add --transport http tron https://<host>/tron/mcp --header "Authorization: Bearer $(cat ~/.config/tron/laptop.token)"
```

Over stdio, on a node of the installation:

```bash
claude mcp add tron --env TRON_TOKEN="$(cat ~/.config/tron/laptop.token)" \
    -- php <root>/extension/tron/bin/php/tron.php serve --siteaccess=<sa>
```

An absolute path works from any directory: `tron.php` changes into the installation root itself. Rather than the
token in the client's configuration, `--token-file=<file>` keeps it in a 0600 file:

```bash
claude mcp add tron -- php <root>/extension/tron/bin/php/tron.php serve --siteaccess=<sa> --token-file=$HOME/.config/tron/laptop.token
```

Check it: `claude mcp list` shows the server as connected; in a session, `/mcp` lists its tools. Ask "Who am I in
tron?" and the agent calls `tron_whoami`.

## 5. VS Code (GitHub Copilot agent mode)

`.vscode/mcp.json` in the workspace (or the user configuration through **MCP: Open User Configuration**). The
`inputs` block asks for the token once and keeps it in VS Code's secret storage, never in the file.

Over HTTP:

```json
{
  "inputs": [
    { "type": "promptString", "id": "tron-token", "description": "tron token", "password": true }
  ],
  "servers": {
    "tron": {
      "type": "http",
      "url": "https://<host>/tron/mcp",
      "headers": { "Authorization": "Bearer ${input:tron-token}" }
    }
  }
}
```

Over stdio (VS Code running on the server, or through Remote SSH):

```json
{
  "inputs": [
    { "type": "promptString", "id": "tron-token", "description": "tron token", "password": true }
  ],
  "servers": {
    "tron": {
      "type": "stdio",
      "command": "php",
      "args": [ "<root>/extension/tron/bin/php/tron.php", "serve", "--siteaccess=<sa>" ],
      "env": { "TRON_TOKEN": "${input:tron-token}" }
    }
  }
}
```

Start the server from the **Start** link above its entry, open the Chat view, choose **Agent** mode, and pick the
tools with the tools button. Copilot asks before it runs a tool that is not read only; tron's `readOnlyHint`
tells it which ones are.

## 6. What to try first

| Ask | Tools |
|---|---|
| "Who am I, and what can I do here?" | `tron_whoami`, `tron_status` |
| "Find the articles about pricing." | `search_query` |
| "Show node 2 and its children." | `node_read`, `node_tree` |
| "Which settings differ between the two siteaccesses?" | `ini_diff` |

Everything the agent did is in Setup > tron > Audit, and as a story in Setup > tron > Activity.

---

Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved. Licensed under the GNU General Public License v2.0 (or any later version).
