set -euo pipefail

# sshd uses the first value it reads, and Ubuntu's cloud-init
# file at 50-cloud-init.conf can turn passwords back on,
# so this file is named to sort first.
cat > /etc/ssh/sshd_config.d/10-guppi.conf << SSH
PermitRootLogin no
PasswordAuthentication no
KbdInteractiveAuthentication no
PubkeyAuthentication yes
SSH

sshd -t
systemctl reload ssh

echo "Root and password sign-in are now turned off."
