# Runner for `jt ci:docker`: runs `./scripts/jt.sh ci` inside its own Docker
# daemon (Docker-in-Docker), so the host only needs Docker. Every image, container
# and volume the pipeline creates lives in this container's /var/lib/docker, an
# anonymous volume that `docker run --rm` deletes when the run ends.
# Pinned by digest (docker 29 dind, 2026-12-20); bump deliberately.
FROM docker:29-dind@sha256:2e5afaf0dca61bfd7da2939d4d446772b9fdcd2f9da0d18a4613d4a454dfb30c

# An optional extra CA (secret "ca", from JT_CI_CA_BUNDLE) lets apk work behind a
# TLS-intercepting proxy; it is not kept in the image.
RUN --mount=type=secret,id=ca,required=false \
    if [ -s /run/secrets/ca ]; then cat /run/secrets/ca >> /etc/ssl/certs/ca-certificates.crt; fi; \
    apk add --no-cache bash coreutils grep git tar

COPY entrypoint.sh /usr/local/bin/jt-ci-runner
RUN chmod +x /usr/local/bin/jt-ci-runner

ENTRYPOINT ["jt-ci-runner"]
