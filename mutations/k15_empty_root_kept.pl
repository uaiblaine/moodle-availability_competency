# Store an empty tree instead of no restriction.
s/\$change->after = empty\(\$tree->c\) \? null : json_encode\(\$tree\);/\$change->after = json_encode(\$tree);/;
