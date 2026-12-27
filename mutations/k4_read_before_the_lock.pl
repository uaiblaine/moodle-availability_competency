# Read the restriction before taking the lock: one saved while the cleanup waited for it would be lost.
s/( *\$DB->execute\("UPDATE [^\n]*\n) *return (\$DB->get_field\([^\n]*\n)/        \$availability = $2$1        return \$availability;\n/;
