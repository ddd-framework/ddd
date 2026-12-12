# The image of the manual gVisor check (run-sandbox-tests-under-gvisor.sh): PHP, bubblewrap 0.8.0 and util-linux 2.38.1
# of Debian bookworm, iptables for runsc's sandbox network.
FROM php:8.3-cli-bookworm
RUN apt-get update \
    && apt-get install -y --no-install-recommends bubblewrap iproute2 iptables procps util-linux busybox \
    && docker-php-ext-install posix \
    && rm -rf /var/lib/apt/lists/*
