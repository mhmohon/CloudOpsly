@include('scripts.partials.prelude')
@include('scripts.sites.partials.vars')
@include('scripts.sites.partials.nginx')

step "Updating Nginx"
write_nginx
