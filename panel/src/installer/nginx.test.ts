import { describe, expect, it } from 'vitest'
import { NGINX_RULES, nginxRules } from './nginx'

/** The top-level `location` lines of a block, in order. */
function locations(rules: string): string[] {
  return rules.split('\n').filter((line) => line.startsWith('location '))
}

describe('NGINX_RULES', () => {
  it('serves only assets, media, and panel code as files and runs only index.php and the installer', () => {
    expect(locations(NGINX_RULES)).toEqual([
      'location ^~ /assets/ {',
      'location ^~ /media/ {',
      'location ~ ^/(pro|extensions/[a-z0-9][a-z0-9-]*)/panel/.+\\.(js|css|woff2|png|jpe?g|webp)$ {',
      'location ~ ^/\\.well-known/((acme-challenge|cpanel-dcv)/[A-Za-z0-9_-]+|pki-validation/[A-Za-z0-9_-]+\\.txt)$ {',
      'location / {',
      'location = /index.php {',
      'location = /install.php {',
    ])
    expect(NGINX_RULES).toContain('location / {\n    rewrite ^ /index.php last;\n}')
    expect(NGINX_RULES).toMatch(
      /location = \/index\.php \{\n {4}include fastcgi_params;\n {4}fastcgi_param SCRIPT_FILENAME \$document_root\/index\.php;\n {4}fastcgi_pass [^\n]+\n {4}fastcgi_read_timeout 300;\n\}/,
    )
    // The single-file installer runs only while the file exists.
    expect(NGINX_RULES).toMatch(
      /location = \/install\.php \{\n {4}try_files \$uri =404;\n {4}include fastcgi_params;\n {4}fastcgi_param SCRIPT_FILENAME \$document_root\/install\.php;\n/,
    )
    // A certificate authority reads its validation files, which only exist or answer 404.
    expect(NGINX_RULES).toContain(
      'pki-validation/[A-Za-z0-9_-]+\\.txt)$ {\n    try_files $uri =404;\n}',
    )
    // Scripts, pages, and .htaccess files in media/ answer 404.
    expect(NGINX_RULES).toContain(
      '\\.(php[0-9]?|phtml|phar|html?|svgz|xml|htaccess)$ {\n        return 404;',
    )
    // SVG is served with a policy that runs and loads nothing.
    expect(NGINX_RULES).toContain(
      `add_header Content-Security-Policy "default-src 'none'; style-src 'unsafe-inline'; sandbox" always;`,
    )
    // No rule runs other .php files or serves private folders.
    expect(NGINX_RULES).not.toMatch(/location ~[^\n]*\\\.php\$ \{\n\s+(include|fastcgi)/)
    for (const folder of ['storage', 'src', 'vendor', 'schema', 'config.php']) {
      expect(NGINX_RULES).not.toContain(`/${folder}`)
    }
  })

  it('has balanced braces, as a complete set of locations for a server block', () => {
    let depth = 0

    for (const character of NGINX_RULES.replace(/#[^\n]*/g, '')) {
      if (character === '{') depth++
      if (character === '}') depth--
      expect(depth).toBeGreaterThanOrEqual(0)
    }

    expect(depth).toBe(0)
  })
})

describe('nginxRules', () => {
  it('keeps the rules for the domain root', () => {
    expect(nginxRules('')).toBe(NGINX_RULES)
    expect(nginxRules('/')).toBe(NGINX_RULES)
  })

  it('prefixes every location, the fallbacks, and the script for a subfolder', () => {
    const rules = nginxRules('/cms/')

    expect(locations(rules)).toEqual([
      'location ^~ /cms/assets/ {',
      'location ^~ /cms/media/ {',
      'location ~ ^/cms/(pro|extensions/[a-z0-9][a-z0-9-]*)/panel/.+\\.(js|css|woff2|png|jpe?g|webp)$ {',
      'location ~ ^/cms/\\.well-known/((acme-challenge|cpanel-dcv)/[A-Za-z0-9_-]+|pki-validation/[A-Za-z0-9_-]+\\.txt)$ {',
      'location /cms/ {',
      'location = /cms/index.php {',
      'location = /cms/install.php {',
    ])
    expect(rules).toContain('try_files $uri /cms/index.php$is_args$args;')
    expect(rules).toContain('rewrite ^ /cms/index.php last;')
    expect(rules).toContain('fastcgi_param SCRIPT_FILENAME $document_root/cms/index.php;')
    expect(rules).toContain('fastcgi_param SCRIPT_FILENAME $document_root/cms/install.php;')
    expect(rules).not.toMatch(/[^s] \/(index|install)\.php|\^~ \/media\//)
  })
})
