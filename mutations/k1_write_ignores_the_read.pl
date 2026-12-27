# Work from the restriction the scan read: one saved while the cleanup runs would be lost.
s/\$before = \(string\)static::lock_availability\(\$table, \(int\)\$record->id\);/static::lock_availability(\$table, (int)\$record->id); \$before = \$record->availability;/;
