# Read the item without its lock: another request could save a restriction before the write, and lose it.
s/\$DB->execute\("UPDATE \{\{\$table\}\} SET course = course WHERE id = \?", \[\$id\]\);//;
