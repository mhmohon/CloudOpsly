step "Updating plugins"
wpq plugin update --all || echo "::warn:: Some plugins could not be updated."
