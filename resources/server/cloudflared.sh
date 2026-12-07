set -euo pipefail

export DEBIAN_FRONTEND=noninteractive

apt_lock_wait=(-o DPkg::Lock::Timeout=600)

environment_file=/etc/guppi/cloudflared.env
unit_file=/etc/systemd/system/cloudflared.service

printf '\n==> %s\n' "Connecting the server to Cloudflare Tunnel"

current_token=$(sed -n 's/^TUNNEL_TOKEN=//p' "$environment_file" 2> /dev/null || true)

if [ "$CLOUDFLARED_REPLACE_TOKEN" != yes ]; then
    if [ -n "$current_token" ] && [ "$current_token" != "$CLOUDFLARED_TOKEN" ]; then
        echo "cloudflared already has another tunnel’s token, so it stays as it is. Run guppi server:tunnel to change the tunnel."
        exit 0
    fi

    if [ "$current_token" = "$CLOUDFLARED_TOKEN" ] && systemctl is-active --quiet cloudflared; then
        echo "cloudflared already runs with this token."
        exit 0
    fi
fi

if ! command -v cloudflared > /dev/null; then
    mkdir -p --mode=0755 /usr/share/keyrings
    curl -fsSL https://pkg.cloudflare.com/cloudflare-main.gpg -o /usr/share/keyrings/cloudflare-main.gpg
    echo 'deb [signed-by=/usr/share/keyrings/cloudflare-main.gpg] https://pkg.cloudflare.com/cloudflared any main' > /etc/apt/sources.list.d/cloudflared.list
    apt-get "${apt_lock_wait[@]}" update -q
    apt-get "${apt_lock_wait[@]}" -y -q install cloudflared
fi

# "cloudflared service install" writes the token into the unit, which
# every user can read, so it lives in a root-only file instead.
if [ "$current_token" != "$CLOUDFLARED_TOKEN" ]; then
    install -d -m 700 /etc/guppi
    (umask 077 && printf 'TUNNEL_TOKEN=%s\n' "$CLOUDFLARED_TOKEN" > "$environment_file")
fi

unit=$(cat << UNIT
[Unit]
Description=Cloudflare Tunnel
After=network-online.target
Wants=network-online.target

[Service]
EnvironmentFile=$environment_file
ExecStart=$(command -v cloudflared) --no-autoupdate tunnel run
Restart=on-failure
RestartSec=5

[Install]
WantedBy=multi-user.target
UNIT
)

if [ "$(cat "$unit_file" 2> /dev/null || true)" != "$unit" ]; then
    printf '%s\n' "$unit" > "$unit_file"
    systemctl daemon-reload
fi

systemctl enable --quiet cloudflared

if systemctl is-active --quiet cloudflared; then
    # This SSH session may run through the tunnel, so cloudflared
    # restarts only once the session has had time to end.
    systemd-run --quiet --on-active=5 systemctl restart cloudflared
else
    systemctl restart cloudflared
fi
