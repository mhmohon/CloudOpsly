@if ($token)
# The token goes in through the environment, so it never appears in a process list
# or in the repository's saved configuration.
export GIT_CONFIG_COUNT=1
export GIT_CONFIG_KEY_0=http.https://github.com/.extraheader
GIT_CONFIG_VALUE_0="AUTHORIZATION: basic $(printf 'x-access-token:%s' {{ $token }} | base64 -w0)"
export GIT_CONFIG_VALUE_0
@elseif (! empty($deployKey))
# The site's deploy key reads the repository over SSH. It is kept where only root can read
# it, and git only talks to a host with GitHub's real host keys.
PANEL_KEY_DIR=/root/.cloud-panel/deploy-keys
install -d -m 700 /root/.cloud-panel "$PANEL_KEY_DIR"
(umask 077 && printf '%s' {{ $deployKey }} | base64 -d > "$PANEL_KEY_DIR/$SITE_USER")
(umask 077 && printf '%s\n' {{ $githubKnownHosts }} > "$PANEL_KEY_DIR/github_known_hosts")
export GIT_SSH_COMMAND="ssh -i $PANEL_KEY_DIR/$SITE_USER -o IdentitiesOnly=yes -o BatchMode=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile=$PANEL_KEY_DIR/github_known_hosts"
@endif
