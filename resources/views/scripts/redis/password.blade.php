@include('scripts.partials.prelude')
@include('scripts.sites.partials.vars')

step "Changing the password"
@include('scripts.redis.partials.secure')
@include('scripts.redis.partials.user')

step "Updating the site"
@include('scripts.redis.partials.site-set')
@include('scripts.redis.partials.reload')
