#!/usr/bin/env bash
#
# Static DB-naming gate for BudgetCheck migrations.
#
# Tables, indexes, primary keys and foreign keys must carry the `bc_` app
# prefix and fit the 30-character portability ceiling INCLUDING the physical
# Nextcloud table prefix (`oc_` by default). Column names carry no app prefix
# (same policy as check-db-live.sh) but must fit the same ceiling. Multi-line
# addColumn / addIndex declarations are scanned too, so this gate cannot pass
# while the live-schema audit fails on an over-long identifier.
set -euo pipefail

APP_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
MIGRATION_DIR="${APP_ROOT}/lib/Migration"

if [[ ! -d "${MIGRATION_DIR}" ]]; then
	echo "Migration directory not found: ${MIGRATION_DIR}" >&2
	exit 1
fi

MAX_IDENTIFIER_LEN=30
STRICT_PREFIX="bc_"
# Physical identifiers are prefixed by Nextcloud (oc_ by default); the logical
# budget is the ceiling minus that prefix. Override with TABLE_PREFIX=... .
TABLE_PREFIX="${TABLE_PREFIX:-oc_}"
PREFIX_LEN=${#TABLE_PREFIX}
errors=0

report() {
	local kind="$1" name="$2" file="$3" reason="$4"
	echo "ERROR ${file}: ${kind} '${name}' ${reason}." >&2
	errors=$((errors + 1))
}

while IFS= read -r file; do
	# createTable('bc_...') logical names.
	while IFS= read -r table; do
		[[ -z "${table}" ]] && continue
		if [[ "${table}" != ${STRICT_PREFIX}* ]]; then
			report table "${table}" "${file}" "must use '${STRICT_PREFIX}' prefix"
		fi
		if (( ${#table} + PREFIX_LEN > MAX_IDENTIFIER_LEN )); then
			report table "${table}" "${file}" "physical length $(( ${#table} + PREFIX_LEN )) (with '${TABLE_PREFIX}') exceeds ${MAX_IDENTIFIER_LEN}"
		fi
	done < <(rg -o --replace '$1' "createTable\\('([a-zA-Z0-9_]+)'\\)" "${file}")

	# Index / primary-key / foreign-key names, including multi-line calls and
	# trailing commas before the closing parenthesis.
	while IFS= read -r ident; do
		[[ -z "${ident}" ]] && continue
		if [[ "${ident}" != ${STRICT_PREFIX}* ]]; then
			report identifier "${ident}" "${file}" "must use '${STRICT_PREFIX}' prefix"
		fi
		if (( ${#ident} + PREFIX_LEN > MAX_IDENTIFIER_LEN )); then
			report identifier "${ident}" "${file}" "physical length $(( ${#ident} + PREFIX_LEN )) (with '${TABLE_PREFIX}') exceeds ${MAX_IDENTIFIER_LEN}"
		fi
	done < <(rg -U -o --replace '$1' "(?:setPrimaryKey|addIndex|addUniqueIndex|addForeignKeyConstraint)\\([^;]*?'([a-zA-Z0-9_]+)'\\s*,?\\s*\\)" "${file}")

	# addColumn('<name>', ...) column names, including multi-line declarations.
	# Columns are not app-prefixed, so only the length ceiling applies.
	# Non-literal first arguments ($var / Catalog::CONST) cannot be resolved
	# statically; the catalog constants themselves are short by contract.
	while IFS= read -r column; do
		[[ -z "${column}" ]] && continue
		if (( ${#column} > MAX_IDENTIFIER_LEN )); then
			report column "${column}" "${file}" "length ${#column} exceeds ${MAX_IDENTIFIER_LEN}"
		fi
	done < <(rg -U -o --replace '$1' "addColumn\\(\\s*'([a-zA-Z0-9_]+)'" "${file}")
done < <(rg --files "${MIGRATION_DIR}" -g "Version*.php" | sort)

if (( errors > 0 )); then
	echo "DB naming check failed with ${errors} issue(s)." >&2
	exit 1
fi

echo "DB naming check passed for budgetcheck."
