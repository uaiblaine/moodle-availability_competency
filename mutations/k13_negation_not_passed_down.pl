# Judge the conditions of a tree without the negation of its operator.
s/return isset\(\$tree->op\) && \(\$tree->op === '!&' \|\| \$tree->op === '!\|'\);/return false;/;
