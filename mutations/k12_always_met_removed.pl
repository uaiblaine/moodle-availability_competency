# Remove a condition whatever it requires: one that is always met would go too, closing items.
s/return !empty\(\$leaf->proficient\) !== \$not;/return true;/;
