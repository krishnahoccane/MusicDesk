# Enterprise Connect — Hierarchy

The chain is a strict tree of installations. Each node knows:

- **itself** — one `enterprise_installations` row with `is_self = true`, carrying
  its `node_uuid`, normalized `domain`, `role` (`root | intermediate | leaf`),
  `depth` (0 at the root, increasing downward) and the last-known `root_domain`.
- **its parent** — a single `enterprise_connections` row, `direction = to_parent`.
- **its children** — `enterprise_connections` rows, `direction = from_child`.

## Depth

Depth is assigned by the parent during the connection handshake: a child's depth
is `parent.depth + 1` (see [ONBOARDING.md](ONBOARDING.md)). The spec requires at
least four levels; the chain supports as many as `max_chain_depth`
(`config/enterprise-connect.php`, default 10).

## Only the immediate neighbour is contacted

A node never addresses a distant node directly. A release created at E reaches A by
E→D→C→B→A, each hop re-mirroring and re-forwarding. A decision made at A reaches E
by A→B→C→D→E, each hop relaying. This keeps every trust relationship pairwise and
lets any node be replaced or re-hosted without the rest of the chain holding a
direct reference to it.

## Identity is portable

Because identity is the `node_uuid`, a node can migrate to a new domain (see
[ROOT_HOST.md](ROOT_HOST.md)) without losing its place in the hierarchy: the
`node_uuid` is preserved and the parent/children keep pointing at the same node.

## Where it is shown

**Enterprise → Overview** renders the known nodes, the parent link, the connected
children and this node's depth and role. The data comes straight from
`enterprise_installations` and `enterprise_connections`.
