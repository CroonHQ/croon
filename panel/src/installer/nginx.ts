/**
 * The nginx rules that do what Croon's .htaccess files do: serve only
 * `assets/` and `media/` (and the built panel code of Pro and extensions,
 * and certificate validation files) as files, never run or list anything in
 * `media/`, send every other request to `index.php`, and run no other PHP file but the
 * single-file installer while it is there. The same block as the
 * installation guide's (https://croon.dev/docs/installation › nginx), shown when the installer finds private files served.
 */
export const NGINX_RULES = `location ^~ /assets/ {
    try_files $uri =404;
    expires 30d;
}

# The media library: files only, never run, never listed; documents and
# archives as downloads; captions as text; SVG that runs and loads nothing;
# readable from any origin. A derived image not made yet goes to index.php,
# which makes it, and so does a file of any other type, sent as a download.
location ^~ /media/ {
    autoindex off;
    expires 1y;
    add_header Cache-Control immutable always;
    add_header X-Content-Type-Options nosniff always;
    add_header Access-Control-Allow-Origin * always;
    location ~* \\.(php[0-9]?|phtml|phar|html?|svgz|xml|htaccess)$ {
        return 404;
    }
    location ~* \\.(pdf|txt|csv|docx|xlsx|pptx|docm|xlsm|pptm|odt|ods|odp|zip)$ {
        expires 1y;
        add_header Cache-Control immutable always;
        add_header X-Content-Type-Options nosniff always;
        add_header Access-Control-Allow-Origin * always;
        add_header Content-Disposition attachment always;
        charset utf-8;
    }
    location ~* \\.(vtt|srt)$ {
        expires 1y;
        add_header Cache-Control immutable always;
        add_header X-Content-Type-Options nosniff always;
        add_header Access-Control-Allow-Origin * always;
        types { text/vtt vtt; application/x-subrip srt; }
        try_files $uri /index.php$is_args$args;
    }
    location ~* \\.svg$ {
        expires 1y;
        add_header Cache-Control immutable always;
        add_header X-Content-Type-Options nosniff always;
        add_header Access-Control-Allow-Origin * always;
        add_header Content-Security-Policy "default-src 'none'; style-src 'unsafe-inline'; sandbox" always;
        try_files $uri /index.php$is_args$args;
    }
    try_files $uri /index.php$is_args$args;
}

# The built panel code of Pro and of extensions: scripts, styles, fonts,
# and images only, never their PHP or anything else of theirs.
location ~ ^/(pro|extensions/[a-z0-9][a-z0-9-]*)/panel/.+\\.(js|css|woff2|png|jpe?g|webp)$ {
    try_files $uri =404;
}

# The files a certificate authority reads to issue or renew the site's
# certificate (Let's Encrypt, cPanel's AutoSSL), named as tokens so no
# script runs; Croon's own addresses under /.well-known/ go to index.php.
location ~ ^/\\.well-known/((acme-challenge|cpanel-dcv)/[A-Za-z0-9_-]+|pki-validation/[A-Za-z0-9_-]+\\.txt)$ {
    try_files $uri =404;
}

# Everything else, config.php, storage/, schema/, src/, and vendor/
# included, goes to the front controller and is never served as a file.
location / {
    rewrite ^ /index.php last;
}

location = /index.php {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root/index.php;
    fastcgi_pass php; # the PHP-FPM socket or upstream of the site
    fastcgi_read_timeout 300;
}

# The single-file installer, so the rules can be in place before Croon is:
# it deletes itself once the release is unpacked, and then answers 404.
location = /install.php {
    try_files $uri =404;
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root/install.php;
    fastcgi_pass php; # the PHP-FPM socket or upstream of the site
    fastcgi_read_timeout 300;
}`

/**
 * The rules for an installation in a subfolder (`example.com/cms/`): every
 * location, the fallbacks, and the script's path carry its path.
 */
export function nginxRules(basePath: string): string {
  const prefix = basePath.replace(/\/+$/, '')

  if (prefix === '') return NGINX_RULES

  return NGINX_RULES.replaceAll('^~ /assets/', `^~ ${prefix}/assets/`)
    .replaceAll('^~ /media/', `^~ ${prefix}/media/`)
    .replaceAll('location / {', `location ${prefix}/ {`)
    .replaceAll('~ ^/(pro|extensions', `~ ^${prefix}/(pro|extensions`)
    .replaceAll('~ ^/\\.well-known/', `~ ^${prefix}/\\.well-known/`)
    .replaceAll(/ \/(index|install)\.php/g, ` ${prefix}/$1.php`)
    .replaceAll(/\$document_root\/(index|install)\.php/g, `$document_root${prefix}/$1.php`)
}
