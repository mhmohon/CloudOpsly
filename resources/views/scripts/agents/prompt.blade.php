@include('scripts.partials.prelude')
@include('scripts.agents.partials.env')
# Sends one message from the panel to {!! $label->value !!} and prints its answer between
# the ::reply:: markers, which the panel shows as the reply.

step "Asking {!! $label->value !!}"
PROMPT={{ $prompt }}
if [ ! -x "$AGENT_BIN" ] || ! id "$AGENT_USER" >/dev/null 2>&1; then
    echo "{!! $label->value !!} isn't installed on this server any more. Install it again from the panel."
    exit 1
fi
echo "::reply::"
# Run in an || list, so a failing agent does not trip the prelude's error trap.
code=0
@if ($agent->value === 'openclaw')
run_agent "$AGENT_BIN" agent --agent main --message "$PROMPT" --timeout 840 < /dev/null || code=$?
@elseif ($agent->value === 'claude-code')
run_agent "$AGENT_BIN" --bare -p "$PROMPT" --permission-mode bypassPermissions @if ($continue)--continue @endif< /dev/null || code=$?
@else
@if ($continue)
run_agent "$AGENT_BIN" exec --sandbox danger-full-access resume --last "$PROMPT" < /dev/null || code=$?
@else
run_agent "$AGENT_BIN" exec --skip-git-repo-check --sandbox danger-full-access "$PROMPT" < /dev/null || code=$?
@endif
@endif
echo
echo "::reply-end::"
if [ "$code" -ne 0 ]; then
    echo "{!! $label->value !!} exited with status $code."
fi
exit "$code"
