set -euo pipefail

marker="$1"

# Exit code 3 means there is nothing to replace, so Guppi can tell a
# server that was set up elsewhere from a replacement that failed.
# Guppi removes the marker itself once it trusts the new key.
[ -f "$marker" ] || exit 3

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

ssh-keygen -q -t ed25519 -N '' -C '' -f "${work}/ssh_host_ed25519_key"

mkdir "${work}/old"
mv /etc/ssh/ssh_host_* "${work}/old/" 2> /dev/null || true
mv "${work}/ssh_host_ed25519_key" "${work}/ssh_host_ed25519_key.pub" /etc/ssh/

if ! sshd -t; then
    rm -f /etc/ssh/ssh_host_ed25519_key /etc/ssh/ssh_host_ed25519_key.pub
    mv "${work}"/old/* /etc/ssh/
    exit 1
fi

systemctl reload ssh 2> /dev/null || systemctl reload sshd

rm -f /var/lib/cloud/instance/user-data.txt /var/lib/cloud/instance/user-data.txt.i

cat /etc/ssh/ssh_host_ed25519_key.pub
