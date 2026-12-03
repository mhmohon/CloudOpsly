step "Updating themes"
wpq theme update --all || echo "::warn:: Some themes could not be updated."
