FROM docker.io/library/redis@sha256:7f7d30b7fdd09467bac58198a1f166dd69789d348d4fe859cccb20e0cf287fbe

# Retain the Redis 7.4.12 binary and install the Alpine OpenSSL, BusyBox and zlib security updates.
ARG TARGETARCH
RUN set -eu; \
    case "$TARGETARCH" in \
        amd64) \
            arch=x86_64; \
            ssl=15d086380f44305b1d40ebed3baeaa27985a7db03045dc0c0e3f586baac71da6; \
            crypto=762d658b351f5854816a2586af41b0f260797359208c29bf211aabf592829ae9; \
            busybox=1c3138a1842c863c899d5d5a4b49aef813eae37ebbe94649f3382cde0fdd86c1; \
            binsh=8ec24d6982d3c74bc27c45acb0fc89e402da5afcab51bb92afc6f2d2a30f5197; \
            ssl_client=3d24ab37673b49eb45f3be3c69966150d36edc0d3973ab293be32aaf4cfe716d; \
            zlib=a271d6491037f7037010ac98b40f7d2b81c733f425b20294ee771b6ed7571038 ;; \
        arm64) \
            arch=aarch64; \
            ssl=2a45d4a4023329815c6fc1c4a18ad59584f00b9cd82a8d64b90519b1034ab399; \
            crypto=a22ab2d4e0413ea6ac2d2050b84c7ac609b581d1ecdb3abbc86a350c5fc37c64; \
            busybox=8771168337e078615fee25a7133e8198f189659b9d7dbc5960747af1b6a446c7; \
            binsh=4eea396b5b23f40d6eaa74c2526c6524111b020d3c0688099350b49ccb47516c; \
            ssl_client=a969541084ce021de17efdd3de3a0269b16e0246a12a120bcad4c5c7907c2a54; \
            zlib=279972bab4f817182d9617984880bc29471f1d3016f92265be10d71e6f95ca74 ;; \
        *) exit 1 ;; \
    esac; \
    cd /tmp; \
    set -- ./libssl3-3.5.10-r0.apk ./libcrypto3-3.5.10-r0.apk \
        ./busybox-1.37.0-r24.apk ./busybox-binsh-1.37.0-r24.apk ./ssl_client-1.37.0-r24.apk ./zlib-1.4-r0.apk; \
    for file do \
        path="alpine/v3.22/main/$arch/${file#./}"; \
        wget -q -O "$file" "https://dl-cdn.alpinelinux.org/$path" || \
            wget -O "$file" "https://dl-4.alpinelinux.org/$path"; \
    done; \
    printf '%s  %s\n' "$ssl" "$1" "$crypto" "$2" "$busybox" "$3" "$binsh" "$4" \
        "$ssl_client" "$5" "$zlib" "$6" | sha256sum -c -; \
    apk verify "$@"; \
    apk add --no-network --repositories-file /dev/null "$@"; \
    rm "$@"
