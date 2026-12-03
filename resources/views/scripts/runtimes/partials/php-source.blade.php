. /etc/os-release
if grep -rqsE "ondrej/php|packages\.sury\.org/php" /etc/apt/sources.list /etc/apt/sources.list.d/; then
    echo "The PHP package repository is already set up."
elif [ "$VERSION_CODENAME" = jammy ] || [ "$VERSION_CODENAME" = noble ]; then
    add-apt-repository -y ppa:ondrej/php
else
    # Newer Ubuntu releases are not in the Launchpad PPA yet; the same maintainer
    # publishes them at packages.sury.org.
    echo "Using packages.sury.org for PHP on Ubuntu $VERSION_ID ($VERSION_CODENAME)."
    curl -fsSL https://packages.sury.org/debsuryorg-archive-keyring.deb -o /tmp/debsuryorg-archive-keyring.deb
    dpkg -i /tmp/debsuryorg-archive-keyring.deb
    rm -f /tmp/debsuryorg-archive-keyring.deb
    echo "deb [signed-by=/usr/share/keyrings/debsuryorg-archive-keyring.gpg] https://packages.sury.org/php/ $VERSION_CODENAME main" > /etc/apt/sources.list.d/php-sury.list
fi
"${APT[@]}" update
