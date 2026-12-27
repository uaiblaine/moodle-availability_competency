# Store an empty tree instead of no restriction.
s/return empty\(\$tree->c\) \? null : json_encode\(\$tree\);/return json_encode(\$tree);/;
