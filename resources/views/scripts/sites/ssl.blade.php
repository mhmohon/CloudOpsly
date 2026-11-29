@include('scripts.partials.prelude')
@include('scripts.sites.partials.vars')
@include('scripts.sites.partials.nginx')

@include('scripts.sites.partials.ssl', ['optional' => false])
