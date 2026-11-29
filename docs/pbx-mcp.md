# PBX MCP Server pilot

AiPBX can serve four read-only tools to native MCP clients. The bundled **PBX MCP Server**
plugin starts disabled.

1. Enable **PBX MCP Server** in **Integrations → Plugins**.
2. In **API Keys**, create a dedicated token with only the `mcp:read` permission.
   Set an expiry and add the MCP client's source address to the token's IP allowlist.
3. In your MCP client, select **Streamable HTTP** and enter
   `https://pbx.example.com/api/plugins/pbx-mcp` with your PBX hostname. Set its
   `Authorization` header to `Bearer <token>` using the client's secret storage.

The pilot supports MCP revisions `2025-11-25` and `2025-06-18` with JSON replies.
Use a native client that supports a custom authorization header. Browser origins
are refused. OAuth discovery and per-user authorization for hosted connectors are planned
separately. A pilot token grants these four summaries for the entire PBX.

| Tool | Input | Returns |
| --- | --- | --- |
| `pbx_health` | None | Most recent check states and times |
| `extension_status` | Internal `extension` as a string | Active status, DND and the SIP device states, when available |
| `queue_summary` | None | Waiting call counts and IDs for up to 100 active queues |
| `call_statistics` | Optional `hours` from 1 to 24 | Aggregate call counts and call durations in seconds |

Tool responses exclude credentials, recordings, transcripts, caller numbers,
employee names and raw Asterisk output. Revoke the API key to remove access for
a client, or disable the plugin to turn off the endpoint for all clients.
