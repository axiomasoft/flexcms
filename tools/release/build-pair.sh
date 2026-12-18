#!/bin/bash
# Invoke under stand.lock. Only the caller may promote the tested directory.
set -euo pipefail
cms=${1:?read-only CMS vendor}
store=${2:?read-only Store vendor}
dist=${3:?T25 dist}
theme=${4:?Themeply distribution}
out=${5:?new absolute staging directory}
[[ $out = /* && "$(realpath -m "$out")/" != "$PWD/"* && ! -e $out && ! -L $out ]]
[[ -z $(git status --porcelain) ]]
product=$(git rev-parse HEAD)
previous=$(git rev-parse HEAD^)
t25=a1d9e7c8c3a1e7d77211d0a83e684d7958f7bb14
git merge-base --is-ancestor "$t25" "$previous"
for sha in "$previous" "$product"; do
    git diff --exit-code --quiet "$t25" "$sha" -- profiles
done
work=$(mktemp -d "$(dirname "$out")/.pair.XXXXXXXX")
trap 'rm -rf -- "$work"' EXIT
trap 'exit 130' INT TERM
mkdir "$work/previous"
for profile in cms store; do
    for dir in previous current; do
        [[ $(git rev-parse HEAD) = "$product" ]]
        args=("$work/$profile")
        if [[ $dir = previous ]]; then args=("$work/previous/$profile" --previous); fi
        bash tools/release/build-current.sh "$profile" "${!profile}" "$dist" "$theme" "${args[@]}"
        (cd "${args[0]}" && sha256sum -c application.zip.sha256)
    done
done
[[ $(git rev-parse HEAD) = "$product" && -z $(git status --porcelain) ]]
git archive "$product" profiles/{workspace,origins,locks,providers,writers,theme}.json profiles/repository.sha256 |
    tar -xf - -C "$work"
printf '%s\n' "$product" > "$work/product.sha"
printf '%s\n' "$previous" > "$work/previous/product.sha"
mv -Tn "$work" "$out"
[[ ! -e $work ]]
trap - EXIT
