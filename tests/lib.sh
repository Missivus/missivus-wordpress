# Shared by the test scripts. Source it; do not run it.

repo_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

set -a
. "$repo_root/tests/images.env"
set +a

# export_tree <directory>: the plugin as committed (MISSIVUS_TREE, default HEAD). The checkout itself
# is never mounted into a container, so a local .env.local cannot reach one. MISSIVUS_TREE=worktree
# takes uncommitted files too, but still nothing that git ignores.
export_tree() {
  mkdir -p "$1"
  if [ "${MISSIVUS_TREE:-HEAD}" = worktree ]; then
    (cd "$repo_root" && git ls-files -co --exclude-standard -z | while IFS= read -r -d '' f; do
      if [ -e "$f" ]; then printf '%s\0' "$f"; fi
    done | tar --null -T - -cf -) | tar -xf - -C "$1"
  else
    git -C "$repo_root" archive "${MISSIVUS_TREE:-HEAD}" | tar -xf - -C "$1"
  fi
}

# image_for <prefix> <php version> <suffix>: image_for WP 8.3 APACHE
image_for() {
  local name="$1_${2/./}_$3"
  [ -n "${!name:-}" ] || { echo "No pinned image $name in tests/images.env" >&2; return 1; }
  echo "${!name}"
}
