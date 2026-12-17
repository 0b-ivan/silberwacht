# WordPress-CMS (azerothcore/acore-cms): WordPress + Plugin "AzerothCore Wordpress Integration".
# Accounts entstehen bei der WP-Registrierung per SOAP ("account create"), Charakter-Tools/Shop über DB + SOAP.
# PHP-FPM ohne Webserver: Caddy (sw-web) liefert die Dateien aus demselben Volume und spricht FastCGI auf :9000.
FROM wordpress:7.1.2-php8.3-fpm
ARG ACMS_SHA=640460d39c5a20871f47bcbe81f0a199d6a8b977
RUN echo 'Acquire::Retries "5"; Acquire::http::Timeout "30";' > /etc/apt/apt.conf.d/80-wiederholen   # Mirror-Aussetzer in der CI
RUN apt-get update && apt-get install -y --no-install-recommends \
      libgmp-dev libicu-dev libxml2-dev libonig-dev less patch \
 && docker-php-ext-configure intl \
 && docker-php-ext-install -j"$(nproc)" gmp intl soap pdo_mysql mbstring \
 && rm -rf /var/lib/apt/lists/* \
 && curl -fsSL -o /usr/local/bin/wp https://github.com/wp-cli/wp-cli/releases/download/v2.12.0/wp-cli-2.12.0.phar \
 && chmod +x /usr/local/bin/wp \
 && mkdir -p /opt/acore-wp-plugins \
 && curl -fsSL "https://github.com/azerothcore/acore-cms/archive/$ACMS_SHA.tar.gz" \
      | tar xz --strip-components=3 -C /opt/acore-wp-plugins "acore-cms-$ACMS_SHA/src/acore-wp-plugin" \
 && test -f /opt/acore-wp-plugins/vendor/autoload.php \
 && cd /opt/acore-wp-plugins/src/Hooks/WooCommerce \
 && sed -i -e 's/\$obj = "Shop Item";/$obj = "Shop";/' \
      -e 's/"This item has been sent from the Shop\."/"Dieser Gegenstand kommt aus dem Shop der Website."/' \
      -e 's|<label for="acore_msg_dest">Send a message (optional):</label>|<label for="acore_msg_dest">Nachricht (optional):</label>|' ItemSend.php \
 && sed -i -e 's|You have to create a character in-game to use this service|Leg zuerst im Spiel einen Charakter an.|' \
      -e 's|placeholder="Character name..."|placeholder="Name des Charakters"|' \
      -e 's|Please <a href="/wp-login.php">log-in</a> or <a href="/wp-login.php?action=register">register</a> an account.|Bitte <a href="/wp-login.php">melde dich an</a> oder <a href="/wp-login.php?action=register">registriere dich</a>.|' FieldElements.php \
 && grep -q '"Shop";' ItemSend.php && grep -q 'Nachricht (optional)' ItemSend.php && grep -q 'Leg zuerst' FieldElements.php && grep -q 'Name des Charakters' FieldElements.php \
 && sed -i -e 's|Your account is banned!|Dein Konto ist gesperrt.|' \
      -e 's|You have no deleted characters to restore.|Du hast keine gelöschten Charaktere, die sich wiederherstellen lassen.|' \
      -e 's|<label for="acore_char_sel">Select the character: </label>|<label for="acore_char_sel">Charakter: </label>|' FieldElements.php \
 && sed -i -e 's|<span>Please select the guild master of the guild whose name you wish to change.</span>|<span>Wähle den Gildenmeister der Gilde, die umbenannt werden soll.</span>|' \
      -e 's|<label for="acore_new_guild_name">Please enter a new guild name:</label>|<label for="acore_new_guild_name">Neuer Gildenname:</label>|' GuildChange.php \
 && sed -i -e 's|<p>Please enter the name you would like to unlock.</p>|<p>Gib den Namen ein, der freigegeben werden soll.</p>|' NameUnlock.php \
 && sed -i -e "s|<em>Restored items will be sent to the selected characters mailbox.</em>|<em>Zurückgeholte Gegenstände kommen per Post zum gewählten Charakter.</em>|" \
      -e "s|<em>Items you sold to a vendor or disenchanted also cost the gold or materials you got for them. They are taken from the character's bags or bank when you check out. The character can be online, or fully logged out (no character of the account in game or at the character screen) for at least a minute.</em>|<em>Verkaufte oder entzauberte Gegenstände kosten zusätzlich das Gold bzw. die Materialien, die du dafür bekommen hast. Beides wird beim Bezahlen aus den Taschen oder der Bank des Charakters genommen. Der Charakter darf dabei online sein oder muss seit mindestens einer Minute ganz abgemeldet sein (kein Charakter des Kontos im Spiel oder in der Charakterauswahl).</em>|" \
      -e 's|<div id="loader-icon">Loading...</div>|<div id="loader-icon">Wird geladen …</div>|' \
      -e 's|<span>There are no items to recover for the selected character</span>|<span>Für diesen Charakter gibt es nichts zum Zurückholen.</span>|' \
      -e 's|<span>We could not load your deleted items, please try again later.</span>|<span>Deine gelöschten Gegenstände ließen sich nicht laden. Bitte versuch es später noch einmal.</span>|' \
      -e 's|<th scope="col">ITEMS</th>|<th scope="col">GEGENSTÄNDE</th>|' ItemRestoration.php \
 && grep -q 'Neuer Gildenname' GuildChange.php && grep -q 'Charakter: </label>' FieldElements.php && grep -q 'Zurückgeholte Gegenstände' ItemRestoration.php && grep -q 'freigegeben werden' NameUnlock.php
# SW-668: Redis-Objekt-Cache – PHP-Erweiterung phpredis + Plugin „Redis Object Cache“ (Till Krüss), beide fest auf eine Version.
# init.sh kopiert das Plugin und den eigenen Drop-in (object-cache.php) bei jedem Start nach wp-content/.
ARG PHPREDIS_VERSION=6.3.0
ARG REDIS_CACHE_VERSION=3.1.1
ARG REDIS_CACHE_SHA256=551121b940085387596361b389c255bb1a08f3f69766f6ef6bb2decaa6d9c387
RUN yes '' | pecl install "redis-$PHPREDIS_VERSION" \
 && docker-php-ext-enable redis \
 && rm -rf /tmp/pear \
 && curl -fsSL -o /tmp/redis-cache.zip "https://downloads.wordpress.org/plugin/redis-cache.$REDIS_CACHE_VERSION.zip" \
 && echo "$REDIS_CACHE_SHA256  /tmp/redis-cache.zip" | sha256sum -c - \
 && mkdir -p /opt/sw-plugins \
 && php -r '$z = new ZipArchive; if ($z->open("/tmp/redis-cache.zip") !== true || !$z->extractTo("/opt/sw-plugins")) exit(1);' \
 && rm /tmp/redis-cache.zip \
 && test -f /opt/sw-plugins/redis-cache/includes/object-cache.php \
 && php -m | grep -qx redis
# Golden Image: Zusatz-Plugins und deutsche Sprachpakete fest im Image (feste Versionen, Prüfsummen), nichts wird beim Start geladen.
# init.sh kopiert sie beim ersten Start nach wp-content/ (Plugins nach plugins/, Sprachdateien nach languages/).
ARG WP_DE_SHA256=c80443f16b31794fb664e268b2fee36da493d49e65d626769a1f7e04fe5521f6
ARG WOO_VERSION=11.3.2
ARG WOO_SHA256=fc14c4f29b37ce23074bddd243784dcffdd4f991cfe87c24c2a5ff3278881455
ARG WOO_DE_SHA256=724b4677160e92968d18eb43d2d0e0f6d8381be2133f710df6e97beb1082fb4c
ARG MYCRED_VERSION=4.0.5
ARG MYCRED_SHA256=488b93e0f8f455b8cbf5e8d6347fed21ac3b1616b9ff1678bc9a209edde170f2
RUN set -eu; dl() { curl -fsSL -o "/tmp/$1" "$2" && echo "$3  /tmp/$1" | sha256sum -c - ; } \
 && mkdir -p /opt/sw-plugins /opt/sw-languages/plugins \
 && dl wp-de.zip "https://downloads.wordpress.org/translation/core/7.1.2/de_DE.zip" "$WP_DE_SHA256" \
 && dl woo.zip "https://downloads.wordpress.org/plugin/woocommerce.$WOO_VERSION.zip" "$WOO_SHA256" \
 && dl woo-de.zip "https://downloads.wordpress.org/translation/plugin/woocommerce/$WOO_VERSION/de_DE.zip" "$WOO_DE_SHA256" \
 && dl mycred.zip "https://downloads.wordpress.org/plugin/mycred.$MYCRED_VERSION.zip" "$MYCRED_SHA256" \
 && php -r 'foreach (["wp-de"=>"/opt/sw-languages","woo"=>"/opt/sw-plugins","woo-de"=>"/opt/sw-languages/plugins","mycred"=>"/opt/sw-plugins"] as $f=>$t) { $z = new ZipArchive; if ($z->open("/tmp/$f.zip") !== true || !$z->extractTo($t)) exit(1); }' \
 && rm /tmp/*.zip \
 && test -f /opt/sw-plugins/woocommerce/woocommerce.php && test -f /opt/sw-plugins/mycred/mycred.php \
 && test -f /opt/sw-languages/de_DE.mo && test -f /opt/sw-languages/plugins/woocommerce-de_DE.mo
COPY object-cache.php sw-takt.php /opt/sw-redis/
# SW-732: deutsche Wartungsseite statt „Briefly unavailable for scheduled maintenance“ (init.sh → wp-content/maintenance.php)
COPY maintenance.php /opt/sw-wp/maintenance.php

# Eigene Korrekturen am Plugin (patch -p1 relativ zu src/acore-wp-plugin)
COPY patches /opt/sw-cms-patches
RUN cd /opt/acore-wp-plugins && for p in /opt/sw-cms-patches/*.patch; do patch -p1 --forward < "$p"; done
COPY php.ini /usr/local/etc/php/conf.d/sw-cms.ini
COPY fpm-pool.conf /usr/local/etc/php-fpm.d/zz-sw-pool.conf
COPY sw-register.php sw-site.php sw-shop.php sw-livemap.php sw-pfad-netz.php sw-portal.php sw-zeitung.php sw-ereignisse.php sw-admin.php sw-ruhm.php sw-features.php sw-download.php sw-apps.php sw-sonntag.php sw-build.php sw-bildarchiv.php sw-redaktion.php sw-tor.php sw-atom.php sw-einrichtung.php sw-registrierung.php sw-mail.php sw-soap.php sw-db.php sw-hinweise.php /opt/sw-mu-plugins/
COPY features /opt/sw-features
COPY theme-sw /opt/sw-theme
COPY content /opt/sw-content
COPY site-setup.sh /usr/local/bin/sw-cms-site-setup.sh
COPY shop-setup.sh /usr/local/bin/sw-cms-shop-setup.sh
COPY shop-catalog.json shop-catalog.php /opt/sw-shop/
COPY shop-images /opt/sw-shop/images
COPY init.sh /usr/local/bin/sw-cms-init.sh
ENTRYPOINT ["bash", "/usr/local/bin/sw-cms-init.sh"]
CMD ["php-fpm"]
