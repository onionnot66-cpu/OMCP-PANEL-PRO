FROM debian:bookworm-slim
RUN apt-get update && apt-get install -y --no-install-recommends openssh-server \
    && passwd -d root \
    && rm -f /etc/ssh/ssh_host_* \
    && rm -rf /var/lib/apt/lists/* \
    && mkdir -p /jail/server /omcp-keys \
    && chown root:root /jail && chmod 0755 /jail
COPY sshd_config /etc/ssh/omcp_direct_config
COPY entrypoint.sh /usr/local/bin/omcp-direct-sftp
RUN chmod 0755 /usr/local/bin/omcp-direct-sftp
EXPOSE 2222
ENTRYPOINT ["/usr/local/bin/omcp-direct-sftp"]
