set -euo pipefail

export DEBIAN_FRONTEND=noninteractive

# A new server is still running cloud-init and its first package updates, which
# hold dpkg's lock, so provisioning waits for them instead of failing.
cloud-init status --wait > /dev/null 2>&1 || true
apt_lock_wait=(-o DPkg::Lock::Timeout=600)

step() {
    printf '\n==> %s\n' "$1"
}

step "Updating packages"
apt-get "${apt_lock_wait[@]}" update -q
apt-get "${apt_lock_wait[@]}" -y -q -o Dpkg::Options::=--force-confold upgrade
apt-get "${apt_lock_wait[@]}" -y -q install ca-certificates curl gnupg jq unattended-upgrades age zstd

step "Installing rclone ${RCLONE_VERSION}"
# Ubuntu's own rclone is too old for Hetzner and
# for uploads into buckets with object lock.
if [ "$(rclone version 2> /dev/null | head -n 1 | awk '{print $2}')" != "v${RCLONE_VERSION}" ]; then
    apt-get "${apt_lock_wait[@]}" -y -q remove rclone > /dev/null 2>&1 || true
    rclone_package="rclone-v${RCLONE_VERSION}-linux-$(dpkg --print-architecture).deb"
    rclone_folder="$(mktemp -d)"
    curl -fsSL "https://downloads.rclone.org/v${RCLONE_VERSION}/${rclone_package}" -o "${rclone_folder}/${rclone_package}"
    curl -fsSL "https://downloads.rclone.org/v${RCLONE_VERSION}/SHA256SUMS" -o "${rclone_folder}/SHA256SUMS"
    (cd "$rclone_folder" && grep " ${rclone_package}\$" SHA256SUMS | sha256sum --check --strict -)
    dpkg -i "${rclone_folder}/${rclone_package}"
    rm -rf "$rclone_folder"
fi

step "Using UTC for the server clock"
timedatectl set-timezone UTC

step "Installing Docker"
if ! command -v docker > /dev/null; then
    install -m 0755 -d /etc/apt/keyrings
    curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
    chmod a+r /etc/apt/keyrings/docker.asc
    codename="$(. /etc/os-release && echo "$VERSION_CODENAME")"
    echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu ${codename} stable" > /etc/apt/sources.list.d/docker.list
    apt-get "${apt_lock_wait[@]}" update -q
    apt-get "${apt_lock_wait[@]}" -y -q install docker-ce docker-ce-cli containerd.io docker-buildx-plugin
fi

docker_settings='{"log-driver": "local", "log-opts": {"max-size": "50m", "max-file": "5"}}'
current_docker_settings="$(cat /etc/docker/daemon.json 2> /dev/null || echo '{}')"

# Guppi's settings are merged into any already there, such as registry mirrors.
merged_docker_settings="$(jq -S -n --argjson current "$current_docker_settings" --argjson guppi "$docker_settings" '$current * $guppi')"

# Restarting Docker restarts every container, so
# it only happens when the settings change.
if [ "$(jq -S . <<< "$current_docker_settings")" != "$merged_docker_settings" ]; then
    echo "$merged_docker_settings" > /etc/docker/daemon.json
    systemctl restart docker
fi

step "Creating the ${GUPPI_USER} user"
if ! id "$GUPPI_USER" > /dev/null 2>&1; then
    adduser --disabled-password --gecos "" "$GUPPI_USER"
fi

usermod -aG docker "$GUPPI_USER"

echo "${GUPPI_USER} ALL=(ALL) NOPASSWD:ALL" > "/etc/sudoers.d/90-${GUPPI_USER}"
chmod 440 "/etc/sudoers.d/90-${GUPPI_USER}"
visudo -cf "/etc/sudoers.d/90-${GUPPI_USER}"

user_home="$(getent passwd "$GUPPI_USER" | cut -d: -f6)"
install -d -m 700 -o "$GUPPI_USER" -g "$GUPPI_USER" "${user_home}/.ssh"
touch "${user_home}/.ssh/authorized_keys"

if [ -f /root/.ssh/authorized_keys ]; then
    cat /root/.ssh/authorized_keys "${user_home}/.ssh/authorized_keys" | sort -u > "${user_home}/.ssh/authorized_keys.new"
    mv "${user_home}/.ssh/authorized_keys.new" "${user_home}/.ssh/authorized_keys"
fi

chown "$GUPPI_USER:$GUPPI_USER" "${user_home}/.ssh/authorized_keys"
chmod 600 "${user_home}/.ssh/authorized_keys"

step "Adding ${SWAP_SIZE} of swap"
if ! swapon --show | grep -q /swapfile; then
    fallocate -l "$SWAP_SIZE" /swapfile
    chmod 600 /swapfile
    mkswap /swapfile
    swapon /swapfile
    grep -q '^/swapfile' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab
fi

echo 'vm.swappiness=10' > /etc/sysctl.d/90-guppi.conf
sysctl -q --system

step "Limiting the system journal to 500 MB"
mkdir -p /etc/systemd/journald.conf.d
printf '[Journal]\nSystemMaxUse=500M\n' > /etc/systemd/journald.conf.d/90-guppi.conf
systemctl restart systemd-journald

step "Installing security updates automatically, with reboots at ${REBOOT_TIME} UTC"
cat > /etc/apt/apt.conf.d/52guppi << APT
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";
Unattended-Upgrade::Automatic-Reboot "true";
Unattended-Upgrade::Automatic-Reboot-Time "${REBOOT_TIME}";
APT

if [ -n "$CLOUDFLARED_TOKEN" ]; then
    step "Connecting the server to Cloudflare Tunnel"

    if ! command -v cloudflared > /dev/null; then
        mkdir -p --mode=0755 /usr/share/keyrings
        curl -fsSL https://pkg.cloudflare.com/cloudflare-main.gpg -o /usr/share/keyrings/cloudflare-main.gpg
        echo 'deb [signed-by=/usr/share/keyrings/cloudflare-main.gpg] https://pkg.cloudflare.com/cloudflared any main' > /etc/apt/sources.list.d/cloudflared.list
        apt-get "${apt_lock_wait[@]}" update -q
        apt-get "${apt_lock_wait[@]}" -y -q install cloudflared
    fi

    # "cloudflared service install" writes the token into the unit, which
    # every user can read, so it lives in a root-only file instead.
    install -d -m 700 /etc/guppi
    (umask 077 && printf 'TUNNEL_TOKEN=%s\n' "$CLOUDFLARED_TOKEN" > /etc/guppi/cloudflared.env)

    cat > /etc/systemd/system/cloudflared.service << UNIT
[Unit]
Description=Cloudflare Tunnel
After=network-online.target
Wants=network-online.target

[Service]
EnvironmentFile=/etc/guppi/cloudflared.env
ExecStart=$(command -v cloudflared) --no-autoupdate tunnel run
Restart=on-failure
RestartSec=5

[Install]
WantedBy=multi-user.target
UNIT

    systemctl daemon-reload
    systemctl enable cloudflared
    systemctl restart cloudflared
fi

step "Preparing folders for Guppi"
install -d -m 700 /etc/guppi
install -d -m 755 /var/lib/guppi
install -d -m 700 /var/backups/guppi

step "The server is ready"
