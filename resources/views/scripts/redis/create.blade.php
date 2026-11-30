@include('scripts.partials.prelude')
@include('scripts.sites.partials.vars')
# Gives an existing site its own Redis user and points the site at it. Safe to run again.

step "Turning on Redis users"
@include('scripts.redis.partials.secure')

step "Creating the Redis user"
@include('scripts.redis.partials.user')

step "Updating the site"
@include('scripts.redis.partials.site-set')
@include('scripts.redis.partials.reload')
