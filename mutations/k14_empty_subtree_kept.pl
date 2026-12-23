# Keep a subtree the cleanup emptied: core counts it as met.
s/if \(empty\(\$child->c\)\) \{/if (false) {/;
