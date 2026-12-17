# Local studio block scaffold and usage report

Run with PHP 8.3+ from the prepared cms or studio application, with the repository at
`/repo`. Inputs are trusted local JSON exports, never PHP definitions. No database,
HTTP endpoint, discovery of executable files, or application mutation is involved.
The command loads `vendor/autoload.php` from the current application directory;
`CheckOverride` uses the installed Blade compiler to inspect template properties.
It fails explicitly if that application autoloader is missing.

```sh
out=$(mktemp -d)
php /repo/tools/schema/studio/usage.php generate /repo/tools/schema/studio/pickup.description.json compact "$out"
php /repo/tools/schema/studio/usage.php report /repo/tools/schema/studio/pickup.description.json /repo/tools/schema/studio/pickup.export.json s1 limit /repo
```

The scaffold contains a native `Definition::describe()`, the selected Blade variant
and a JSON description with only fields allowing `local`. Both descriptions declare
the mandatory `default` and the selected variant, explicitly pointing to the same
generated Blade (for `compact`, both use `compact.blade.php`). Selecting `default`
produces one variant. No variant fallback is enabled. For an explicitly reviewed
new package, place these files in its `blocks/studio_pickup_points/` directory,
autoload `Studio\Generated\` from `blocks/`, and register
`Studio\Generated\studio_pickup_points\Definition::class` with the package manifest's
`->components([...])`. Pass that package as the usual `BlockPackageSource` with
namespace prefix `Studio\Generated\`. `CompileBlocks` remains the sole compiler.
The example uses the existing block key; replace the key in the prepared description
before registering a new component alongside the original to avoid duplicate ownership.
The items reader is the existing `Studio\Pickup\Queries\ListPickupPoints`; the example
retains its `publicData` contract and uses `title` and `address` from that contract.

For an update, export each already validated document with
`StudioUsage::exportDocument($project, $scope, $validated)`. This calls
`CollectReferences::handle()` and keeps every placement's full instance chain.
Save the resulting rows in `documents`. `references` is the collector's unchanged
`toArray()` output, not a list deduplicated by block type. The example is synthetic.
A placement is a potential user of every described field, including defaults and
shared values; the report does not claim that the field occurs as an explicit override.
Shared-section references are a separate list for the selected project; they are not
project template copies and may include other block types.

Add project/theme copies to `copies`, scoped by `project`, with explicit metadata,
local template, previous vendor snapshot and target vendor source paths relative to
one source root. Supply the saved old snapshot even when the target source changes;
never substitute the new source for a missing old snapshot. For the unchanged s1
example both sources equal b1; CheckOverride verifies the saved base hash. For a
release comparison, point `currentBase` at the target release and update the prepared
view contract. The report includes original contract version, baseRelease, current
hash, compatibility, baseToNew and baseToLocal. Paths escaping the root fail.
Override metadata uses `requiredSlots`, normalized into CheckOverride's declared
slots exactly as in CompileBlocks. An incomplete nonempty declaration is incompatible
even when the Blade, base hash and view contract version are unchanged.
No files are executed, overwritten or removed by report. It emits review evidence;
compatibility decisions remain with CheckOverride and the release owner.

To repeat generation, remove only the three generated files in the temporary directory
and rerun the same command. An occupied directory, unknown variant or missing JSON
source fails before generation. Source descriptions, project Blade, schema maps and
C3 deltaDigest remain unchanged. Full BlockResolutionTest belongs to T30.
