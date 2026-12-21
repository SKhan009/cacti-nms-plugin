#!/usr/bin/env bash
# Run only in a disposable AlmaLinux 9.4 build container, not on the collector.
set -euo pipefail
source /etc/os-release
[[ $ID == almalinux && $VERSION_ID == 9.4 && $(uname -m) == x86_64 ]]
mkdir -p /etc/yum.repos.d/disabled
mv /etc/yum.repos.d/*.repo /etc/yum.repos.d/disabled/
cat >/etc/yum.repos.d/icct-public-el94.repo <<'EOF'
[baseos]
name=AlmaLinux 9.4 BaseOS
baseurl=https://repo.almalinux.org/vault/9.4/BaseOS/x86_64/os/
enabled=1
gpgcheck=1
gpgkey=file:///etc/pki/rpm-gpg/RPM-GPG-KEY-AlmaLinux-9
[appstream]
name=AlmaLinux 9.4 AppStream
baseurl=https://repo.almalinux.org/vault/9.4/AppStream/x86_64/os/
enabled=1
gpgcheck=1
gpgkey=file:///etc/pki/rpm-gpg/RPM-GPG-KEY-AlmaLinux-9
[crb]
name=AlmaLinux 9.4 CRB
baseurl=https://repo.almalinux.org/vault/9.4/CRB/x86_64/os/
enabled=1
gpgcheck=1
gpgkey=file:///etc/pki/rpm-gpg/RPM-GPG-KEY-AlmaLinux-9
[epel]
name=EPEL 9.4 snapshot 2024-11-12
baseurl=https://archives.fedoraproject.org/pub/archive/epel/9.4-2024-11-12/Everything/x86_64/
enabled=1
gpgcheck=1
gpgkey=https://dl.fedoraproject.org/pub/epel/RPM-GPG-KEY-EPEL-9
EOF
# DNF --forcearch still permits multilib i686 packages; exclude them in this build only.
sed -i "/^\[main\]/a excludepkgs=*.i686,*.i386,*.i586" /etc/dnf/dnf.conf
rpmkeys --import /etc/pki/rpm-gpg/RPM-GPG-KEY-AlmaLinux-9
rpmkeys --import https://dl.fedoraproject.org/pub/epel/RPM-GPG-KEY-EPEL-9
dnf --releasever=9.4 -y swap coreutils-single coreutils
dnf --releasever=9.4 -y --setopt=install_weak_deps=False install \
  dnf-plugins-core rpm-build gcc gcc-c++ make patch pkgconf-pkg-config \
  cairo-devel libpng-devel libjpeg-turbo-devel pango-devel openssl-devel \
  libssh2-devel libuuid-devel zlib-devel libwebp-devel
useradd --create-home --uid 2000 builder
mkdir -p /work /output
cp -a /source/icct_nms /work/
# Use only the pinned source archives; do not copy the previous ARM RPM media into the build.
rm -rf /work/icct_nms/installation/bundles/media
chown -R builder:builder /work /output
runuser -u builder -- python3 /work/icct_nms/installation/cli/build_public_el94.py \
  --output-media /output/rhel-9.4-x86_64
