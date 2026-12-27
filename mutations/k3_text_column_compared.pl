# Compare the restriction in the statement that replaces it: Oracle refuses a text column there.
s/\$DB->set_field\(\$table, 'availability', \$after, \['id' => \$record->id\]\);/\$DB->set_field_select(\$table, 'availability', \$after, 'id = ? AND ' . \$DB->sql_equal('availability', '?'), [\$record->id, \$before]);/;
