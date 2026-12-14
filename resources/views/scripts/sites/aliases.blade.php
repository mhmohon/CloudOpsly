@include('scripts.partials.prelude')
@include('scripts.sites.partials.vars')
@include('scripts.sites.partials.nginx')

{{-- Nginx first, so the aliases answer (with the old certificate) and Let's Encrypt can reach them over HTTP. --}}
step "Updating Nginx"
write_nginx

@include('scripts.sites.partials.ssl', ['optional' => true])
