# Versioned presets and risk policy

Both profiles use the incorporated [rule catalog](../resources/preset.json), derived from Laravel Pint 1.32.4 and the maintainer's predominant project configuration, with the native BracketSmith formatter applied last. No Laravel Pint installation is required. See the [upstream MIT license](../resources/PINT-LICENSE.md). The optional PHP CS Fixer shim is distributed separately under its own license.

The default `bracketsmith` profile disables every rule in the risk table below. `bracketsmith-legacy` retains the reference configuration, including risky rules, subject to authorization and target guards. This is not a guarantee of identical results on every file or runtime.

## Deprecated rule normalization

| Reference rule | Incorporated replacement | Qualification |
| --- | --- | --- |
| `visibility_required` | `modifier_keywords` | Covers visibility including constants; uses the supported replacement configuration. |
| `no_unneeded_curly_braces` | `no_unneeded_braces` | Supported replacement; scope follows its configured options. |
| `single_space_after_construct` | `single_space_around_construct` | Modern combined spacing fixer; follows its configured options. |
| `no_trailing_comma_in_list_call` | `no_trailing_comma_in_singleline` | Single-line coverage; multiline list handling follows retained trailing-comma rules. |

The normalized profile was checked against the reference corpus; incidental differences outside that corpus are possible.

## Risk eligibility

All listed rules are disabled in the conservative profile. To enable one, authorize risk, specify a target no higher than the runtime, and enable the specific rule. The legacy profile requires authorization and a target even if individual risky rules are disabled. The following minimum targets apply to the incorporated options, not to arbitrary future rule versions. The execution runtime must be supported by BracketSmith and the pinned shim.

| Rule | Minimum target | Additional restrictions |
| --- | --- | --- |
| `array_push` | 7.4 | Potential behavior change; review and test. |
| `combine_nested_dirname` | 7.4 | Potential behavior change; review and test. |
| `dir_constant` | 7.4 | Potential behavior change; review and test. |
| `final_public_method_for_abstract_class` | 7.4 | Potential behavior change; review and test. |
| `implode_call` | 7.4 | Potential behavior change; review and test. |
| `is_null` | 7.4 | Potential behavior change; review and test. |
| `long_to_shorthand_operator` | 7.4 | Potential behavior change; review and test. |
| `mb_str_functions` | 7.4 | Requires mbstring and an identical runtime/target major.minor; can change byte-length and encoding semantics. |
| `modernize_strpos` | 8.0 | May introduce str_contains and related PHP 8 functions. |
| `modernize_types_casting` | 7.4 | Potential behavior change; review and test. |
| `no_alias_functions` | 7.4 | Potential behavior change; review and test. |
| `no_homoglyph_names` | 7.4 | Potential behavior change; review and test. |
| `no_trailing_whitespace_in_string` | 7.4 | Potential behavior change; review and test. |
| `no_unneeded_final_method` | 7.4 | Potential behavior change; review and test. |
| `no_unreachable_default_argument_value` | 7.4 | Potential behavior change; review and test. |
| `no_unset_on_property` | 7.4 | Potential behavior change; review and test. |
| `no_useless_sprintf` | 7.4 | Potential behavior change; review and test. |
| `non_printable_character` | 7.4 | Potential behavior change; review and test. |
| `ordered_traits` | 7.4 | Potential behavior change; review and test. |
| `php_unit_set_up_tear_down_visibility` | 7.4 | Potential behavior change; review and test. |
| `phpdoc_readonly_class_comment_to_keyword` | 8.2 | May introduce readonly class syntax. |
| `random_api_migration` | 7.4 | Potential behavior change; review and test. |
| `self_accessor` | 7.4 | Potential behavior change; review and test. |
| `set_type_to_cast` | 7.4 | Potential behavior change; review and test. |
| `static_lambda` | 7.4 | Potential behavior change; review and test. |
| `strict_comparison` | 7.4 | Potential behavior change; review and test. |
| `string_length_to_empty` | 7.4 | Potential behavior change; review and test. |
| `void_return` | 7.4 | Potential behavior change; review and test. |


Risk authorization is not a semantic-equivalence guarantee. In particular, replacing `strlen` with `mb_strlen` can alter UTF-8 byte-length checks. The default never enables that transformation or `modernize_strpos`. Rules not listed in the incorporated catalog, arbitrary external rulesets and unsupported options are rejected. The engine validates the resolved rule options before originals can be modified. PHP lint validates syntax under the executing runtime, not behavior or all minimum-version function availability.

## Catalog

The complete versioned catalog, including deliberately disabled rules and option objects, is the JSON file linked above; the [risk classification](../resources/risky-rules.json) is versioned alongside it. Only these names are customizable. The conservative profile disables risky rules before project overrides are applied.


## Additional explicitly disabled risky rules

The following catalog rules were already disabled in both presets:
`declare_strict_types`, `final_class`, `final_internal_class`,
`phpdoc_to_param_type`, `phpdoc_to_property_type`, `phpdoc_to_return_type`
and `psr_autoloading`. They are classified as risky by the pinned engine.
Their default values are unchanged; explicitly enabling them requires risk
authorization and an explicit compatible target, like the other risky rules.
