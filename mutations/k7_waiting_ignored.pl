# Clean up after this task's own deletion only: a deleted framework would scan the site once per competency.
s/\$competencyids\[\] = self::competencyid_of\(\$task\);//;
