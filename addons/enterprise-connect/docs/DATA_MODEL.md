# Enterprise Connect — Data model

All tables are created **when missing** and **never dropped** on uninstall — they
document what was exchanged across the chain. All live under the add-on's
migrations.

| Table | Purpose | Key columns |
|---|---|---|
| `enterprise_installations` | nodes as this install knows them (one `is_self`) | `node_uuid`, `domain`, `role`, `is_root`, `depth`, `root_domain`, `root_source`, `meta` (`qc_enabled`) |
| `enterprise_connections` | the parent link and each child link | `direction` (`to_parent`/`from_child`), `remote_domain`, `remote_node_uuid`, `parent_endpoint`, `client_id`, `client_secret` (enc), `hmac_secret` (enc), `credential_id`, `status`, `depth` |
| `enterprise_credentials` | API credentials issued to children | `client_id`, `client_secret_hash`, `hmac_secret` (enc), `authorized_domain`, `revoked_at` |
| `enterprise_user_settings` | per-user white-label settings | `user_id`, `whitelabel_enabled`, `whitelabel_domain`, `qc_module_enabled`, `child_whitelabel_enabled`, `approved_by_root` |
| `enterprise_whitelabel_requests` | white-label requests up / decisions down | `request_uuid`, `requested_domain`, `origin_node_uuid`, `origin_domain`, `received_from_domain`, `status`, `hop_path` |
| `enterprise_domains` | authorized custom domains | `domain`, `kind`, `authorized`, `authorized_by_root` |
| `enterprise_release_mappings` | provenance + routing for a release | `release_id`, `origin_node_uuid`, `origin_domain`, `origin_release_id`, `parent_*`, `upstream_release_id`, `upc`, `isrcs`, `submitted_by_name`, `via_domain`, `qc_state`, `hop_path`, `direction` |
| `enterprise_webhook_endpoints` | subscriber URLs | `url`, `secret` (enc), `events`, `active` |
| `enterprise_webhook_events` | immutable emitted/received events | `event_id` (unique), `sequence`, `type`, `version`, `payload`, `source_domain`, `received` |
| `enterprise_webhook_deliveries` | per (endpoint, event) delivery | unique `(endpoint_id, event_id)`, `sequence`, `status`, `attempts`, `next_attempt_at` |
| `enterprise_audit_logs` | append-only chain audit trail | `action`, `summary`, `user_id`, `actor_name`, `peer_domain`, `context` |

## Cross-install identity

There is **no cross-database foreign key** between installations. A remote node is
referenced only by its opaque `node_uuid` + normalized domain. Local foreign keys
(e.g. `release_id`, `credential_id`, `user_id`) stay within one install's database.

## Idempotency keys

- releases: `(origin_node_uuid, origin_release_id)`;
- white-label: `request_uuid`;
- webhooks: `event_id`, and the unique `(endpoint_id, event_id)` delivery pair.
