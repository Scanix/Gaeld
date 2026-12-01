FROM docker.io/library/redis@sha256:7f7d30b7fdd09467bac58198a1f166dd69789d348d4fe859cccb20e0cf287fbe AS transport-roots

FROM docker.io/library/postgres@sha256:ce3efec6bc404f6b15ebf5d9bed6b45a9d4655aea238d7dacc3467ccb05a1175

# The upstream PostgreSQL image has no CA bundle. Mount the reviewed base image’s roots for TLS.
# Keep the signed predecessors' PostgreSQL installation and update Debian's security packages.
RUN --mount=from=transport-roots,source=/etc/ssl/certs/ca-certificates.crt,target=/run/debian-security-ca.pem,ro set -eu; \
    sha256sum /usr/lib/postgresql/16/bin/postgres /usr/lib/postgresql/16/bin/pg_dump /usr/lib/postgresql/16/bin/pg_restore > /tmp/postgresql.sha256; \
    dpkg-query -W -f='${binary:Package} ${Version}\n' > /tmp/packages.before; \
    printf '%s\n' 'deb [signed-by=/usr/share/keyrings/debian-archive-keyring.gpg] https://deb.debian.org/debian-security bookworm-security main' > /tmp/bookworm-security.list; \
    apt_security() { apt-get -o APT::Update::Error-Mode=any -o Acquire::https::CaInfo=/run/debian-security-ca.pem -o Dir::Etc::sourcelist=/tmp/bookworm-security.list -o Dir::Etc::sourceparts=- "$@"; }; \
    apt_security update; \
    DEBIAN_FRONTEND=noninteractive apt_security install -y --no-install-recommends --only-upgrade \
        'libpam-modules=1.5.2-6+deb12u3' 'libpam-modules-bin=1.5.2-6+deb12u3' \
        'libpam-runtime=1.5.2-6+deb12u3' 'libpam0g=1.5.2-6+deb12u3' 'zlib1g=1:1.2.13.dfsg-1+deb12u1'; \
    dpkg-query -W -f='${binary:Package} ${Version}\n' > /tmp/packages.after; \
    awk '$1 !~ /^(libpam-modules|libpam-modules-bin|libpam-runtime|libpam0g|zlib1g)(:|$)/' /tmp/packages.before > /tmp/unchanged.before; \
    awk '$1 !~ /^(libpam-modules|libpam-modules-bin|libpam-runtime|libpam0g|zlib1g)(:|$)/' /tmp/packages.after > /tmp/unchanged.after; \
    cmp /tmp/unchanged.before /tmp/unchanged.after; \
    sha256sum --check /tmp/postgresql.sha256; \
    rm -rf /var/lib/apt/lists/* /tmp/bookworm-security.list /tmp/packages.before /tmp/packages.after /tmp/unchanged.before /tmp/unchanged.after /tmp/postgresql.sha256
