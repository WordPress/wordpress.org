#!/bin/bash
#
# Stands in for SVN in the tests, so that they never reach a server. The repository is a plain directory.
#
# FAKE_SVN/repo      The content of the repository, below /plugins.
# FAKE_SVN/log       One line per command: the subcommand, and the message for a commit.
# FAKE_SVN/reject    If it exists, commits whose message matches this pattern fail.
# FAKE_SVN/failures  If it exists, the number of commands reaching the server which fail from now on.

command=''
options=''
targets=()
message=''
while [ $# -gt 0 ]; do
	case "$1" in
		-m) message="$2"; shift ;;
		-*) options="$options $1" ;;
		*) if [ -z "$command" ]; then command="$1"; else targets+=( "$1" ); fi ;;
	esac
	shift
done

echo "$command${message:+ ${message//$'\n'/ | }}" >> "$FAKE_SVN/log"

case "$command" in
	checkout | up | commit)
		failures=$( cat "$FAKE_SVN/failures" 2>/dev/null || echo 0 )
		if [ "$failures" -gt 0 ]; then
			echo $(( failures - 1 )) > "$FAKE_SVN/failures"
			echo 'svn: E170013: Unable to connect to a repository'
			exit 1
		fi
		;;
esac

case "$command" in
	checkout)
		mkdir -p "${targets[1]}" && echo "${targets[1]}" > "$FAKE_SVN/checkout-path"
		;;
	up)
		checkout=$( cat "$FAKE_SVN/checkout-path" )
		path=${targets[0]#$checkout/}
		[ -d "$FAKE_SVN/repo/$path" ] || exit 0
		mkdir -p "${targets[0]}"
		if [[ "$options" == *immediates* ]]; then
			for directory in "$FAKE_SVN/repo/$path"/*/; do
				mkdir -p "${targets[0]}/$( basename "$directory" )"
			done
		else
			cp -R "$FAKE_SVN/repo/$path/." "${targets[0]}"
		fi
		;;
	mkdir)
		mkdir -p "${targets[@]}"
		;;
	add)
		ls "${targets[@]}" > /dev/null
		;;
	commit)
		if [ -f "$FAKE_SVN/reject" ] && grep -q -f "$FAKE_SVN/reject" <<< "$message"; then
			echo 'svn: E165001: Commit blocked by pre-commit hook'
			exit 1
		fi
		cp -R "${targets[0]}/." "$FAKE_SVN/repo"
		;;
esac
