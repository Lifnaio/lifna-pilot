# Lifna as a hosting provider, v1

Optional. Lets a Pilot team see the sites of a Lifna team, so tasks show their preview environment and recent deploys the same way they do for Upsun. Pilot works fully without it, and works with any Lifna installation, not only Lifna-managed ones.

## Connecting

A team owner or admin enters the Lifna Cloud address under **Settings → Hosting** and chooses **Connect Lifna Cloud**. Pilot then:

1. Reads `{lifna}/.well-known/oauth-authorization-server` (RFC 8414). Every endpoint it lists must be on the same origin as the address the admin typed, which must be `https` and resolve only to public addresses. Pilot checks this before every call and follows no redirects.
2. Registers itself as a public OAuth client named "Lifna Pilot" with its callback URL (RFC 7591).
3. Sends the admin to Lifna's consent screen with PKCE (S256) and `scope=mcp:read`. There the admin signs in to Lifna and chooses what to share: every site in one of their Lifna teams, all their own sites, or a hand-picked list.
4. Swaps the code for an access token and a refresh token, calls `list_sites` once to learn the Lifna team's name for the label, and stores everything encrypted on the team's `hosting_connections` row (`provider = lifna`).

## Calls

Pilot only calls Lifna's read-only MCP tools, as single JSON-RPC `tools/call` requests to `POST {lifna}/api/mcp` with `Authorization: Bearer <access token>`:

| Pilot needs | Tool | Arguments |
| --- | --- | --- |
| Check a linked site and its name | `get_site` | `site` (the site's slug, used as the hosting site id) |
| Preview environment for a branch | `get_site` | environments whose `branch` matches the task's branch |
| Recent deploys of that environment | `list_deployments` | `site`, `environment`, `limit` |
| The newest deploy's log | `get_deployment_log` | `site`, `deployment_id` |
| The connection's label | `list_sites` | none; `team` is the Lifna team the grant covers, or null |

A tool result with `isError: true` means the site or environment isn't available to this connection; Pilot treats it as not found.

## Tokens

Access tokens last an hour. Pilot refreshes them under a per-connection lock, because Lifna rotates refresh tokens and revokes the whole grant if an old one is replayed. A 401 triggers one refresh and one retry. If Lifna refuses the refresh token, the connection stops working and the admin is asked to connect again.

## What Lifna enforces

- The grant reaches only what the admin chose. A team grant follows the admin's role in that Lifna team and stops reaching anything if they leave it.
- Pilot asks for `mcp:read` only, so it can never deploy, back up, clear caches or run Drush.
- Deploy logs come through Lifna's log redactor; they are still untrusted text and are not sent to AI providers (O2).

## Disconnecting

**Disconnect** in Pilot deletes the stored tokens. The grant stays listed in the admin's Lifna account under AI connections until it expires (30 days without use) or they remove it there.
