step "Repairing the database"
wpq db repair || echo "::warn:: Some tables could not be repaired."
wpq db optimize >/dev/null && echo "Tables optimized." || true
