{{-- One Nginx server configuration. $ssl chooses HTTPS with an HTTP redirect, or plain HTTP. $redirectNames, when set, are aliases that answer with a 301 to $mainDomain instead of serving the site. Every value is Script::raw(), validated by the panel. --}}
# Managed by the panel. Changes here are overwritten.
@if ($cacheVariable)
{{-- How long browsers keep a file, by "<the app's own Cache-Control>|<status> <content type> <path>"; the first match wins. A year only for files whose name changes with their content: build folders where every name does, and hashed names in a plain /assets/. An error, a redirect or a page is never kept, not even under such a path, and an app that sends its own Cache-Control keeps it. --}}
map "$upstream_http_cache_control|$status $sent_http_content_type $uri" {!! $cacheVariable !!} {
    default off;
    "~^[^|]" off;
    "~^\|(?!200|206|304)" off;
    "~^\|\d+ text/html" off;
    "~ /build/assets/" 1y;
    "~ /(_next/static|_nuxt|_astro|_app/immutable)/" 1y;
    "~ /assets/([^/]+/)*[^/]+-(?=[\w-]*[A-Z0-9])[\w-]{8}\.(js|css|woff2?)$" 1y;
    "~ /wp-(content|includes)/.+\.(css|js)$" 1d;
    "~ /wp-(content|includes)/.+\.(avif|gif|ico|jpe?g|png|svg|webp|woff2?|ttf|otf)$" 7d;
}

@endif
@if ($ssl)
server {
    listen 80;
    listen [::]:80;
    server_name {!! $serverNames !!};

    location ^~ /.well-known/acme-challenge/ {
        root {!! $acmeRoot !!};
    }

    location / {
@if ($redirectNames)
        return 301 https://{!! $mainDomain !!}$request_uri;
@else
        return 301 https://$host$request_uri;
@endif
    }
}

@if ($redirectNames)
server {
@if ($http2Directive)
    listen 443 ssl;
    listen [::]:443 ssl;
    http2 on;
@else
    listen 443 ssl http2;
    listen [::]:443 ssl http2;
@endif
    server_name {!! $redirectNames !!};

    ssl_certificate /etc/letsencrypt/live/{!! $certName !!}/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/{!! $certName !!}/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_session_cache shared:SSL:10m;
    add_header Strict-Transport-Security "max-age=31536000" always;

    return 301 https://{!! $mainDomain !!}$request_uri;
}

@endif
server {
@if ($http2Directive)
    listen 443 ssl;
    listen [::]:443 ssl;
    http2 on;
@else
    listen 443 ssl http2;
    listen [::]:443 ssl http2;
@endif
    server_name {!! $siteNames !!};

    ssl_certificate /etc/letsencrypt/live/{!! $certName !!}/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/{!! $certName !!}/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_session_cache shared:SSL:10m;
    add_header Strict-Transport-Security "max-age=31536000" always;
@else
@if ($redirectNames)
server {
    listen 80;
    listen [::]:80;
    server_name {!! $redirectNames !!};

    location ^~ /.well-known/acme-challenge/ {
        root {!! $acmeRoot !!};
    }

    location / {
        return 301 http://{!! $mainDomain !!}$request_uri;
    }
}

@endif
server {
    listen 80;
    listen [::]:80;
    server_name {!! $siteNames !!};

    location ^~ /.well-known/acme-challenge/ {
        root {!! $acmeRoot !!};
    }
@endif

    access_log /var/log/nginx/{!! $logName !!}.access.log;
    error_log /var/log/nginx/{!! $logName !!}.error.log;
    charset utf-8;
    add_header X-Content-Type-Options "nosniff" always;
@if ($cacheVariable)
    expires {!! $cacheVariable !!};
@endif

@if ($compression)
    {{-- Ubuntu's nginx.conf turns gzip on for HTML only. Set per site, not in conf.d, where a second "gzip on;" is a duplicate that Nginx refuses. text/html is always included; images, video and woff2 are compressed already. --}}
    gzip on;
    gzip_vary on;
    gzip_proxied any;
    gzip_comp_level 5;
    gzip_min_length 1024;
    gzip_types text/css text/plain text/xml text/javascript application/javascript application/x-javascript application/json application/ld+json application/manifest+json application/xml application/rss+xml application/atom+xml application/wasm application/vnd.ms-fontobject font/ttf font/otf image/svg+xml image/x-icon;

@endif
@if ($kind->value === 'node')
    location / {
        proxy_pass http://127.0.0.1:{!! $nodePort !!};
        proxy_http_version 1.1;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_read_timeout 60s;
        proxy_buffer_size 32k;
        proxy_buffers 16 16k;
    }
@else
    root {!! $webRoot !!};
    index index.php index.html;

@if ($kind->value === 'php')
    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        try_files $uri =404;
        fastcgi_split_path_info ^(.+\.php)(/.+)$;
        fastcgi_pass unix:{!! $phpSocket !!};
        fastcgi_index index.php;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT $realpath_root;
        fastcgi_read_timeout 60s;
        {{-- Nginx's default 4-8k header buffer is too small for Laravel's Vite preload Link header plus its cookies: pages answer 502. --}}
        fastcgi_buffer_size 32k;
        fastcgi_buffers 16 16k;
    }
@elseif ($spa)
    location / {
        try_files $uri $uri/ /index.html;
    }
@else
    location / {
        try_files $uri $uri/ =404;
    }
@endif

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt { access_log off; log_not_found off; }

    location ~ /\.(?!well-known) {
        deny all;
    }
@endif
}
