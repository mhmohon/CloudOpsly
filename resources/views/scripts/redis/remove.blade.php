@include('scripts.partials.prelude')
@include('scripts.sites.partials.vars')
# The site stops using Redis first, so nothing it runs fails on the removed user.

step "Updating the site"
@include('scripts.redis.partials.site-unset')
@include('scripts.redis.partials.reload')

step "Removing the Redis user"
@include('scripts.redis.partials.drop')
