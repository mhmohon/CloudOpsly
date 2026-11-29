@include('scripts.partials.prelude')
@include('scripts.partials.ssh-keys')

echo "Installing {{ count($sshKeys) }} SSH key(s) for the login user and each site user."
@foreach ($users as $sshUser)
write_panel_keys {{ $sshUser }}
@endforeach
