@include('scripts.partials.prelude')
@include('scripts.sites.partials.vars')
# Deploys the latest commit of the site's branch into a new release folder.
# The live site keeps serving the previous release until the new one is built.
# A retry of a failed deploy continues from the step that failed.

@if ($type->value === 'wordpress')
@include('scripts.sites.partials.wordpress-code')
@else
@include('scripts.sites.partials.release')
@endif
