# Compare through the column's collation: MariaDB would take a restriction differing only in case for the one read.
s/\$DB->sql_equal\('availability', '\?'\)/'availability = ?'/;
