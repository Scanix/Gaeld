FROM docker.io/library/redis@sha256:7f7d30b7fdd09467bac58198a1f166dd69789d348d4fe859cccb20e0cf287fbe

# Retain the Redis 7.4.12 binary and install the Alpine OpenSSL, BusyBox and zlib security updates.
ARG TARGETARCH
RUN set -eu; \
    case "$TARGETARCH" in \
        amd64) \
            arch=x86_64; \
            ssl=15d086380f44305b1d40ebed3baeaa27985a7db03045dc0c0e3f586baac71da6; \
            crypto=762d658b351f5854816a2586af41b0f260797359208c29bf211aabf592829ae9; \
            busybox=24beea10e625112dce3cec6cfedffa016416e5ad6a24abb81ab90563fc814f05; \
            binsh=f6fba07eb9d3bcab3c7e07db5edf84241e2aca04064b4f28d113038bb230770d; \
            ssl_client=ed2258c6b66e253d6af00ebd863901f61bc7f69577fd4c1c7aaaeeab747f36ab; \
            zlib=a271d6491037f7037010ac98b40f7d2b81c733f425b20294ee771b6ed7571038 ;; \
        arm64) \
            arch=aarch64; \
            ssl=2a45d4a4023329815c6fc1c4a18ad59584f00b9cd82a8d64b90519b1034ab399; \
            crypto=a22ab2d4e0413ea6ac2d2050b84c7ac609b581d1ecdb3abbc86a350c5fc37c64; \
            busybox=895c2730bdc4197fb3d1da33b8727bb03e9a9df898f73af72e249595930b6cd3; \
            binsh=e49ab2f806786b4cacde3ce8c6bc21ce185272d505b7f89002f7a74e1fe096ae; \
            ssl_client=dcd5a53dfaa2b031a5f347b319c6067efd8466d14e14ffd2ef064442e971e929; \
            zlib=279972bab4f817182d9617984880bc29471f1d3016f92265be10d71e6f95ca74 ;; \
        *) exit 1 ;; \
    esac; \
    cd /tmp; \
    set -- ./libssl3-3.5.10-r0.apk ./libcrypto3-3.5.10-r0.apk \
        ./busybox-1.37.0-r21.apk ./busybox-binsh-1.37.0-r21.apk ./ssl_client-1.37.0-r21.apk ./zlib-1.4-r0.apk; \
    for file do \
        wget -q "https://dl-cdn.alpinelinux.org/alpine/v3.22/main/$arch/${file#./}"; \
    done; \
    printf '%s  %s\n' "$ssl" "$1" "$crypto" "$2" "$busybox" "$3" "$binsh" "$4" \
        "$ssl_client" "$5" "$zlib" "$6" | sha256sum -c -; \
    apk verify "$@"; \
    apk add --no-network --repositories-file /dev/null "$@"; \
    rm "$@"
