# Write whatever the item holds now, as before: a restriction saved while the cleanup runs would be lost.
s/"id = \? AND \{\$unchanged\}", \[\$id, \$before\]/"id = ?", [\$id]/;
