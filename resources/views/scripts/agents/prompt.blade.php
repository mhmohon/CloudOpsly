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
# Run in an || list, so a failing agent does not trip the prelude's error trap.
code=0
@if ($agent->value === 'codex')
# Codex logs its progress to the same output as its answer, so the answer is taken from the
# file -o writes, and the log stays in the task log above the reply. Without approvals
# bypassed, codex exec refuses every command the model wants to run.
REPLY_FILE="$AGENT_HOME/.panel/last-reply"
LOG_FILE=$(mktemp)
rm -f "$REPLY_FILE"
run_agent "$AGENT_BIN" exec @if ($continue)resume --last @endif--skip-git-repo-check --dangerously-bypass-approvals-and-sandbox -o "$REPLY_FILE" "$PROMPT" < /dev/null > "$LOG_FILE" 2>&1 || code=$?
cat "$LOG_FILE"
echo "::reply::"
if [ -s "$REPLY_FILE" ]; then
    cat "$REPLY_FILE"
else
    grep -E '^ERROR: ' "$LOG_FILE" | tail -n 1 || true
fi
rm -f "$LOG_FILE" "$REPLY_FILE"
@else
echo "::reply::"
@if ($agent->value === 'openclaw')
run_agent "$AGENT_BIN" agent --agent main --message "$PROMPT" --timeout 840 < /dev/null || code=$?
@else
run_agent "$AGENT_BIN" --bare -p "$PROMPT" --permission-mode bypassPermissions @if ($continue)--continue @endif< /dev/null || code=$?
@endif
@endif
echo
echo "::reply-end::"
if [ "$code" -ne 0 ]; then
    echo "{!! $label->value !!} exited with status $code."
fi
exit "$code"
