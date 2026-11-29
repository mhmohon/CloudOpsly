@include('scripts.partials.prelude')
@include('scripts.sites.partials.vars')
# Runs a command the user typed, as the site user, in the folder the site is served from.
# The command is one shell-quoted word, so it reaches bash -c exactly as typed.

step "Running the command"
WORK_DIR="{!! $workDir !!}"
if [ ! -d "$WORK_DIR" ]; then
    echo "$WORK_DIR does not exist yet. Deploy the site first."
    exit 1
fi
printf '$ %s\n' {{ $command }}
echo "(as $SITE_USER, in $WORK_DIR)"
echo
cd "$WORK_DIR"
# Run in an || list, so a failing command does not trip the prelude's error trap.
code=0
as_site env CI=true TERM=dumb bash -o pipefail -c {{ $command }} < /dev/null || code=$?
echo
echo "Exited with status $code."
exit "$code"
