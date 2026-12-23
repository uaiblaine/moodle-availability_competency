# Report a restriction somebody else removed meanwhile as changed by the cleanup.
s/if \(\$current === \$change->after\) \{/if (\$current === \$change->after || \$current === null) {/;
