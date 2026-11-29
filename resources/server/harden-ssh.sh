set -euo pipefail

# sshd keeps the first value it reads, and the 50-cloud-init.conf
# file Ubuntu ships can turn passwords back on, so this file
# is named to sort first and be read before that one.
cat > /etc/ssh/sshd_config.d/10-guppi.conf << SSH
PermitRootLogin no
PasswordAuthentication no
KbdInteractiveAuthentication no
PubkeyAuthentication yes
SSH

sshd -t
systemctl reload ssh

echo "Root and password sign-in are now turned off."
