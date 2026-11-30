FROM docker.io/library/redis@sha256:7f7d30b7fdd09467bac58198a1f166dd69789d348d4fe859cccb20e0cf287fbe

# Retain the Redis 7.4.12 binary and install the Alpine OpenSSL and zlib security updates.
ARG TARGETARCH
RUN set -eu; \
    case "$TARGETARCH" in \
        amd64) arch=x86_64; ssl=678f241a05f34858762790eac31599def62e3963702d13c62b0aa4720681fea1; crypto=931ac2f8cd696a47221b6317f650eb5e0ed5bf8f04d34ae7b9573027801d3544; zlib=a271d6491037f7037010ac98b40f7d2b81c733f425b20294ee771b6ed7571038 ;; \
        arm64) arch=aarch64; ssl=7c8f76f087ef0cd74c15c1f64d575fd4e28e05c5db3a6343859b9d098676cb2d; crypto=36392036421de3d71fc815ed771e9c2291bc45c7a336e9651e9dd87d408dee99; zlib=279972bab4f817182d9617984880bc29471f1d3016f92265be10d71e6f95ca74 ;; \
        *) exit 1 ;; \
    esac; \
    cd /tmp; \
    for file in libssl3-3.5.9-r2.apk libcrypto3-3.5.9-r2.apk zlib-1.4-r0.apk; do \
        wget -q "https://dl-cdn.alpinelinux.org/alpine/v3.22/main/$arch/$file"; \
    done; \
    printf '%s  %s\n' "$ssl" libssl3-3.5.9-r2.apk "$crypto" libcrypto3-3.5.9-r2.apk "$zlib" zlib-1.4-r0.apk | sha256sum -c -; \
    apk verify libssl3-3.5.9-r2.apk libcrypto3-3.5.9-r2.apk zlib-1.4-r0.apk; \
    apk add --no-network --repositories-file /dev/null ./libssl3-3.5.9-r2.apk ./libcrypto3-3.5.9-r2.apk ./zlib-1.4-r0.apk; \
    rm libssl3-3.5.9-r2.apk libcrypto3-3.5.9-r2.apk zlib-1.4-r0.apk
