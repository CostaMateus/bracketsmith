<?php

namespace BracketSmith\Tests;

use PHPUnit\Framework\TestCase;

final class DeveloperExperienceTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/bracketsmith-dx-' . bin2hex(random_bytes(8));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (new \FilesystemIterator($this->directory) as $file)
            unlink($file->getPathname());
        rmdir($this->directory);
    }

    private function command(array $args): array
    {
        $process = proc_open(array_merge([ PHP_BINARY, dirname(__DIR__) . '/bin/bracketsmith' ], $args),
            [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes, $this->directory);
        fclose($pipes[ 0 ]);
        $out = stream_get_contents($pipes[ 1 ]);
        $err = stream_get_contents($pipes[ 2 ]);
        fclose($pipes[ 1 ]);
        fclose($pipes[ 2 ]);
        return [ proc_close($process), $out, $err ];
    }

    public function test_git_selection_requires_repository(): void
    {
        [ $code, $out ] = $this->command([ '--dirty', '--output=json' ]);
        $this->assertSame(1, $code);
        $this->assertSame('GIT_REPOSITORY', json_decode($out, true)[ 'diagnostics' ][ 0 ][ 'code' ]);
    }

    public function test_incremental_option_combinations_are_rejected_before_work(): void
    {
        foreach ([ [ '--cache' ], [ '--full', '--cache', '--no-cache' ], [ '--dirty', '--changed-since=HEAD' ],
            [ '--changed-since=' ], [ '--changed-since=--help' ], [ '--help', '--dirty' ], [ '--clear-cache', '--check' ] ] as $args) {
            [ $code, $out ] = $this->command(array_merge($args, [ '--output=json' ]));
            $this->assertSame(1, $code, $out);
            $this->assertSame('error', json_decode($out, true)[ 'status' ]);
        }
    }

    public function test_json_check_and_diff_are_read_only(): void
    {
        $source = '<?php return [1];';
        $path = $this->directory . '/example.php';
        file_put_contents($path, $source);
        $before = filemtime($path);
        [ $code, $out, $err ] = $this->command([ '--check', '--diff', '--output=json', 'example.php' ]);
        $this->assertSame(2, $code, $err . $out);
        $r = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $r[ 'schemaVersion' ]);
        $this->assertSame('changes_required', $r[ 'status' ]);
        $this->assertSame([ 'processed' => 1, 'changed' => 1 ], $r[ 'result' ][ 'stats' ]);
        $this->assertSame('would_change', $r[ 'result' ][ 'files' ][ 0 ][ 'status' ]);
        $this->assertStringContainsString('-<?php return [1];', $r[ 'result' ][ 'files' ][ 0 ][ 'diff' ]);
        $this->assertStringContainsString('+<?php return [ 1 ];', $r[ 'result' ][ 'files' ][ 0 ][ 'diff' ]);
        $this->assertStringContainsString('No newline at end of file', $r[ 'result' ][ 'files' ][ 0 ][ 'diff' ]);
        $this->assertSame($source, file_get_contents($path));
        $this->assertSame($before, filemtime($path));
        $this->assertSame('', $err);
        [ $code, $out ] = $this->command([ '--diff', 'example.php' ]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('+++ b/example.php', $out);
        $this->assertSame($source, file_get_contents($path));
    }

    public function test_json_errors_and_actual_write(): void
    {
        [ $code, $out, $err ] = $this->command([ '--unknown', '--output=json' ]);
        $this->assertSame(1, $code);
        $r = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('INVALID_ARGUMENT', $r[ 'diagnostics' ][ 0 ][ 'code' ]);
        $this->assertFalse($r[ 'complete' ]);
        file_put_contents($this->directory . '/example.php', '<?php return [1];');
        [ $code, $out ] = $this->command([ '--output=json', 'example.php' ]);
        $this->assertSame(0, $code);
        $r = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('changed', $r[ 'result' ][ 'files' ][ 0 ][ 'status' ]);
        $this->assertArrayNotHasKey('diff', $r[ 'result' ][ 'files' ][ 0 ]);
        $this->assertSame('<?php return [ 1 ];', file_get_contents($this->directory . '/example.php'));
    }

    public function test_auxiliary_commands_are_offline_and_init_never_overwrites(): void
    {
        [ $code, $out ] = $this->command([ '--init', '--full', '--target-php=7.4', '--output=json' ]);
        $this->assertSame(0, $code, $out);
        $path = $this->directory . '/bracketsmith.json';
        $original = file_get_contents($path);
        $config = json_decode($original, true);
        $this->assertSame('full', $config[ 'format' ][ 'mode' ]);
        $this->assertFalse($config[ 'format' ][ 'allowRisky' ]);
        $this->assertArrayNotHasKey('include', $config);
        [ $code ] = $this->command([ '--init' ]);
        $this->assertSame(1, $code);
        $this->assertSame($original, file_get_contents($path));
        file_put_contents($path, 'invalid');
        [ $code, $out ] = $this->command([ '--list-rules', '--output=json' ]);
        $this->assertSame(0, $code);
        $r = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        $rules = array_column($r[ 'result' ][ 'rules' ], null, 'name');
        $this->assertTrue($rules[ 'strict_comparison' ][ 'risky' ]);
        $this->assertFalse($rules[ 'strict_comparison' ][ 'safe' ]);
        $this->assertTrue($rules[ 'strict_comparison' ][ 'legacy' ]);
        [ $code, $out ] = $this->command([ '--list-presets', '--output=json' ]);
        $this->assertSame(0, $code);
        $this->assertCount(2, json_decode($out, true)[ 'result' ][ 'presets' ]);
    }

    public function test_declarative_import_does_not_execute_or_enable_risk(): void
    {
        $path = $this->directory . '/fixer.php';
        file_put_contents($path, '<?php use PhpCsFixer\\Config; return (new Config())->setRules(["single_quote"=>true,"strict_comparison"=>true])->setRiskyAllowed(true);');
        [ $code, $out ] = $this->command([ '--import-php-cs-fixer=fixer.php', '--output=json' ]);
        $this->assertSame(0, $code, $out);
        $r = json_decode($out, true, 512, JSON_THROW_ON_ERROR)[ 'result' ];
        $this->assertSame([], $r[ 'candidate' ][ 'include' ]);
        $this->assertFalse($r[ 'candidate' ][ 'format' ][ 'allowRisky' ]);
        $this->assertFalse($r[ 'candidate' ][ 'format' ][ 'rules' ][ 'strict_comparison' ]);
        $this->assertTrue($r[ 'candidate' ][ 'format' ][ 'rules' ][ 'single_quote' ]);
        $this->assertContains('strict_comparison', array_keys($r[ 'disabledRiskyRules' ]));
        $this->assertFileDoesNotExist($this->directory . '/bracketsmith.json');
        file_put_contents($path, '<?php file_put_contents("sentinel", "bad"); return (new \\PhpCsFixer\\Config())->setRules([]);');
        [ $code, $out ] = $this->command([ '--import-php-cs-fixer=fixer.php', '--output=json' ]);
        $this->assertSame(1, $code);
        $this->assertFileDoesNotExist($this->directory . '/sentinel');
        file_put_contents($this->directory . '/pint.json', '{"preset":"laravel","exclude":["vendor"],"rules":{"strict_comparison":true}}');
        [ $code, $out ] = $this->command([ '--import-pint=pint.json', '--output=json' ]);
        $this->assertSame(0, $code, $out);
        $r = json_decode($out, true)[ 'result' ];
        $this->assertFalse($r[ 'candidate' ][ 'format' ][ 'rules' ][ 'strict_comparison' ]);
        $this->assertContains('exclude', $r[ 'omissions' ]);
    }

    public function test_import_and_opt_in_configuration_size_boundaries(): void
    {
        $path = $this->directory . '/source.json';
        $import = '{"rules":{"single_quote":true}}';
        foreach ([ 1048576 => 0, 1048577 => 1 ] as $size => $expected) {
            $bytes = str_pad($import, $size);
            file_put_contents($path, $bytes);
            [ $code, $out ] = $this->command([ '--import-php-cs-fixer=source.json', '--output=json' ]);
            $this->assertSame($expected, $code, $out);
            $this->assertSame($bytes, file_get_contents($path));
            $this->assertFileDoesNotExist($this->directory . '/bracketsmith.json');
        }
        $config = '{"format":{"extensions":[]}}';
        $configPath = $this->directory . '/bracketsmith.json';
        file_put_contents($this->directory . '/input.php', '<?php return [1];');
        foreach ([ 262144 => 2, 262145 => 1 ] as $size => $expected) {
            $bytes = str_pad($config, $size);
            file_put_contents($configPath, $bytes);
            [ $code, $out ] = $this->command([ '--check', '--output=json', 'input.php' ]);
            $this->assertSame($expected, $code, $out);
            $this->assertSame($bytes, file_get_contents($configPath));
            $this->assertSame('<?php return [1];', file_get_contents($this->directory . '/input.php'));
        }
        file_put_contents($configPath, str_pad('{}', 262145));
        [ $code, $out ] = $this->command([ '--check', '--output=json', 'input.php' ]);
        $this->assertSame(2, $code, $out);
    }

    public function test_import_literal_options_and_rejects_duplicates_or_unsupported_rules(): void
    {
        $path = $this->directory . '/fixer.php';
        file_put_contents($path, '<?php return (new \PhpCsFixer\Config())->setRules(["array_syntax"=>["syntax"=>"short"]]);');
        [ $code, $out ] = $this->command([ '--import-php-cs-fixer=fixer.php', '--output=json' ]);
        $this->assertSame(0, $code, $out);
        $r = json_decode($out, true)[ 'result' ];
        $this->assertSame([ 'syntax' => 'short' ], $r[ 'candidate' ][ 'format' ][ 'rules' ][ 'array_syntax' ]);
        $this->assertSame('pending_engine_validation', $r[ 'validation' ]);
        foreach ([
            '{"rules":{"single_quote":false,"single_quote":true}}',
            '{"rules":{"@PSR12":true}}',
            '{"rules":{"unknown_fixer":true}}',
            '{"rules":{"visibility_required":false,"modifier_keywords":true}}',
            '{"rules":{"array_syntax":{"syntax":"short","syntax":"long"}}}',
        ] as $input) {
            file_put_contents($path, $input);
            [ $code, $out ] = $this->command([ '--import-php-cs-fixer=fixer.php', '--output=json' ]);
            $this->assertSame(1, $code, $out);
            $this->assertNull(json_decode($out, true)[ 'result' ][ 'candidate' ]);
        }
        file_put_contents($path, '{"rules":{"declare_strict_types":true}}');
        [ $code, $out ] = $this->command([ '--import-php-cs-fixer=fixer.php', '--output=json' ]);
        $this->assertSame(0, $code);
        $this->assertFalse(json_decode($out, true)[ 'result' ][ 'candidate' ][ 'format' ][ 'rules' ][ 'declare_strict_types' ]);
    }

    public function test_diff_preserves_crlf_and_rejects_unrepresentable_content(): void
    {
        $path = $this->directory . '/file with spaces.php';
        $before = "<?php\r\nreturn [1];\r\n";
        file_put_contents($path, $before);
        [ $code, $out ] = $this->command([ '--diff', '--output=json', 'file with spaces.php' ]);
        $this->assertSame(0, $code);
        $diff = json_decode($out, true)[ 'result' ][ 'files' ][ 0 ][ 'diff' ];
        $this->assertStringContainsString('-return [1];' . "\r\n", $diff);
        $this->assertStringContainsString('+return [ 1 ];' . "\r\n", $diff);
        $this->assertSame($before, file_get_contents($path));
        $bad = "<?php return [1]; // \xFF";
        file_put_contents($path, $bad);
        [ $code, $out ] = $this->command([ '--diff', '--output=json', 'file with spaces.php' ]);
        $this->assertSame(1, $code);
        $this->assertSame('DIFF_UNAVAILABLE', json_decode($out, true)[ 'diagnostics' ][ 0 ][ 'code' ]);
        $this->assertSame($bad, file_get_contents($path));
    }

    public function test_json_reports_partial_core_failure_and_duplicate_attempts(): void
    {
        file_put_contents($this->directory . '/example.php', '<?php return [1];');
        [ $code, $out ] = $this->command([ '--check', '--output=json', 'example.php', 'missing.php', 'example.php' ]);
        $this->assertSame(1, $code);
        $r = json_decode($out, true);
        $this->assertFalse($r[ 'complete' ]);
        $this->assertSame([ 'processed' => 2, 'changed' => 2 ], $r[ 'result' ][ 'stats' ]);
        $this->assertSame([ 1, 2 ], array_column($r[ 'result' ][ 'files' ], 'attempt'));
        $this->assertSame('PATH_REJECTED', $r[ 'diagnostics' ][ 0 ][ 'code' ]);
    }

    public function test_diff_rejects_terminal_control_sequences(): void
    {
        $path = $this->directory . '/example.php';
        foreach ([ "\rOVERWRITE", "\xC2\x9B" . "31m", "\u{2028}", "\u{2029}" ] as $control) {
            $original = "<?php return [1]; /* " . $control . " */";
            file_put_contents($path, $original);
            [ $code, $out, $err ] = $this->command([ '--diff', 'example.php' ]);
            $this->assertSame(1, $code, $out . $err);
            $this->assertStringNotContainsString($control, $out . $err);
            [ $code, $out ] = $this->command([ '--diff', '--output=json', 'example.php' ]);
            $this->assertSame(1, $code);
            $this->assertSame('DIFF_UNAVAILABLE', json_decode($out, true)[ 'diagnostics' ][ 0 ][ 'code' ]);
            $this->assertSame($original, file_get_contents($path));
        }
    }

    public function test_diff_renderer_rejects_unsafe_path_or_either_changed_side(): void
    {
        foreach ([ "\u{2028}", "\u{2029}" ] as $separator)
            foreach ([
                [ 'file' . $separator . '.php', 'old', 'new' ],
                [ 'file.php', 'old' . $separator, 'new' ],
                [ 'file.php', 'old', 'new' . $separator ],
            ] as $case) {
                try {
                    \BracketSmith\Reporting\DiffRenderer::render(...$case);
                    $this->fail('Unsafe diff unexpectedly accepted.');
                } catch (\RuntimeException $error) {
                    $this->assertStringContainsString('Diff cannot safely represent', $error->getMessage());
                }
            }
    }

    public function test_unicode_line_separators_remain_in_formatted_source(): void
    {
        foreach ([ "\u{2028}", "\u{2029}" ] as $separator) {
            $path = $this->directory . '/example.php';
            $original = '<?php return [1]; /* ' . $separator . ' */';
            file_put_contents($path, $original);
            [ $code, $out ] = $this->command([ '--check', '--output=json', 'example.php' ]);
            $this->assertSame(2, $code, $out);
            $this->assertSame($original, file_get_contents($path));
            [ $code, $out ] = $this->command([ 'example.php' ]);
            $this->assertSame(0, $code, $out);
            $this->assertSame('<?php return [ 1 ]; /* ' . $separator . ' */', file_get_contents($path));
            $this->assertSame(0, $this->command([ '--check', 'example.php' ])[ 0 ]);
        }
    }

    public function test_import_refuses_symlinks_and_parent_traversal(): void
    {
        $source = $this->directory . '/source.json';
        file_put_contents($source, '{"rules":{"single_quote":true}}');
        [ $code ] = $this->command([ '--import-php-cs-fixer=../' . basename($this->directory) . '/source.json' ]);
        $this->assertSame(1, $code);
        if (@symlink('source.json', $this->directory . '/alias.json')) {
            [ $code, $out ] = $this->command([ '--import-php-cs-fixer=alias.json', '--output=json' ]);
            $this->assertSame(1, $code);
            $this->assertSame('PATH_REJECTED', json_decode($out, true)[ 'diagnostics' ][ 0 ][ 'code' ]);
        }
    }

    public function test_diagnostic_classification_does_not_depend_on_file_name(): void
    {
        $report = new \BracketSmith\Reporting\ExecutionReport(true, false);
        $report->failure(new \RuntimeException('Invalid, protected or missing full-mode path: write.php'));
        ob_start();
        $report->emit('format', 1, null);
        $out = ob_get_clean();
        $this->assertSame('PATH_REJECTED', json_decode($out, true)[ 'diagnostics' ][ 0 ][ 'code' ]);
    }

    public function test_diff_argument_errors_never_emit_ansi_controls(): void
    {
        $unsafe = "--unknown\x1b[2J";
        [ $code, $out, $err ] = $this->command([ '--diff', $unsafe ]);
        $this->assertSame(1, $code);
        $this->assertStringNotContainsString("\x1b", $out . $err);
    }

    public function test_declarative_catalog_is_opt_in_and_cli_preview_is_read_only(): void
    {
        $bundle = '{"schemaVersion":1,"namespace":"team","presets":{"one":{"extends":["bracketsmith"]}},"customRules":{"comma":{"operation":"space_after_comma","spaces":1}}}';
        file_put_contents($this->directory . '/bundle.json', $bundle);
        file_put_contents($this->directory . '/bracketsmith.json', '{"format":{"extensions":["bundle.json"],"customRules":{"team:comma":true}}}');
        file_put_contents($this->directory . '/input.php', '<?php return [1,2];');
        [ $code, $out ] = $this->command([ '--list-presets', '--output=json' ]);
        $this->assertSame(0, $code);
        $this->assertArrayNotHasKey('extensionPresets', json_decode($out, true)[ 'result' ]);
        [ $code, $out ] = $this->command([ '--list-presets', '--with-extensions', '--output=json' ]);
        if ($code !== 0 && DIRECTORY_SEPARATOR === '\\') {
            $script = '<?php require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';'
                . ' $stages = []; try { $root = \BracketSmith\Extension\SafePath::cwd(); $stages[] = "root";'
                . ' $config = \BracketSmith\Extension\SafePath::file($root,"bracketsmith.json",".json",true); $stages[] = "config-path";'
                . ' \BracketSmith\Extension\SafePath::read($config,262144,"EXTENSION_INVALID"); $stages[] = "config-read";'
                . ' $bundle = \BracketSmith\Extension\SafePath::file($root,"bundle.json",".json",true); $stages[] = "bundle-path";'
                . ' \BracketSmith\Extension\SafePath::read($bundle,262144,"EXTENSION_INVALID"); $stages[] = "bundle-read";'
                . ' } catch (\Throwable $e) { $stages[] = get_class($e); } echo implode(",", $stages);';
            $diagnostic = $this->directory . '/diagnostic.php';
            file_put_contents($diagnostic, $script);
            $proc = proc_open([ PHP_BINARY, $diagnostic ], [ 0=>[ 'pipe','r' ],1=>[ 'pipe','w' ],2=>[ 'pipe','w' ] ], $pipes, $this->directory);
            fclose($pipes[ 0 ]);
            $out .= "\nNative fixture stages: " . stream_get_contents($pipes[ 1 ]);
            fclose($pipes[ 1 ]);
            fclose($pipes[ 2 ]);
            proc_close($proc);
            unlink($diagnostic);
        }
        $this->assertSame(0, $code, $out);
        $this->assertSame('team:one', json_decode($out, true)[ 'result' ][ 'extensionPresets' ][ 0 ][ 'name' ]);
        [ $code, $out ] = $this->command([ '--check', '--diff', '--output=json', 'input.php' ]);
        $this->assertSame(2, $code, $out);
        $result = json_decode($out, true)[ 'result' ];
        $this->assertSame([ 'preset' => null, 'customRules' => [ 'team:comma' ] ], $result[ 'extensions' ]);
        $this->assertStringContainsString('+<?php return [ 1, 2 ];', $result[ 'files' ][ 0 ][ 'diff' ]);
        $this->assertSame('<?php return [1,2];', file_get_contents($this->directory . '/input.php'));
        [ $code, $out ] = $this->command([ '--with-extensions', '--output=json', 'input.php' ]);
        $this->assertSame(1, $code);
        file_put_contents($this->directory . '/bracketsmith.json', '{"format":{"mode":"core","mode":"core"}}');
        $this->assertSame(0, $this->command([ '--list-presets' ])[ 0 ]);
        $this->assertSame(1, $this->command([ '--check', 'input.php' ])[ 0 ]);
    }

    public function test_implicit_configuration_rejects_links_and_non_regular_files(): void
    {
        $path = $this->directory . '/bracketsmith.json';
        $target = $this->directory . '/other.json';
        $source = '<?php return [1];';
        file_put_contents($this->directory . '/input.php', $source);
        file_put_contents($target, '{"format":{"mode":"core"}}');
        if (@symlink($target, $path)) {
            [ $code, $out ] = $this->command([ '--output=json', 'input.php' ]);
            unlink($path);
            $this->assertSame(1, $code, $out);
            $this->assertSame($source, file_get_contents($this->directory . '/input.php'));
            $this->assertSame('{"format":{"mode":"core"}}', file_get_contents($target));
            if (@symlink($this->directory . '/missing.json', $path)) {
                [ $code, $out ] = $this->command([ '--output=json', 'input.php' ]);
                unlink($path);
                $this->assertSame(1, $code, $out);
            }
        }
        if (DIRECTORY_SEPARATOR === '/' && is_readable('/dev/zero') && @symlink('/dev/zero', $path)) {
            try {
                \BracketSmith\Pipeline\Process::run([ PHP_BINARY, dirname(__DIR__) . '/bin/bracketsmith',
                    '--output=json', 'input.php' ], $this->directory, 5);
                $this->fail('A non-terminating configuration target was accepted.');
            } catch (\BracketSmith\Pipeline\ProcessFailure $error) {
                $this->assertStringContainsString('INVALID_CONFIG', $error->getMessage());
            } finally {
                unlink($path);
            }
            $this->assertSame($source, file_get_contents($this->directory . '/input.php'));
        }
        mkdir($path);
        try {
            [ $code, $out ] = $this->command([ '--output=json', 'input.php' ]);
            $this->assertSame(1, $code, $out);
            $this->assertSame($source, file_get_contents($this->directory . '/input.php'));
        } finally {
            rmdir($path);
        }
        file_put_contents($path, '{"format":{"mode":"core"}}');
        $this->assertSame(2, $this->command([ '--check', 'input.php' ])[ 0 ]);
    }

    public function test_oversized_opt_in_is_rejected_but_legacy_size_is_preserved(): void
    {
        file_put_contents($this->directory . '/input.php', '<?php return [1];');
        $padding = str_repeat(' ', 262144);
        $path = $this->directory . '/bracketsmith.json';
        file_put_contents($path, '{' . $padding . '"format":{"mode":"core"}}');
        $this->assertSame(2, $this->command([ '--check', 'input.php' ])[ 0 ]);
        $this->assertSame(1, $this->command([ '--list-presets', '--with-extensions' ])[ 0 ]);
        file_put_contents($path, '{' . $padding . '"f\u006frmat":{"extens\u0069ons":[]}}');
        [ $code, $out ] = $this->command([ '--check', '--output=json', 'input.php' ]);
        $this->assertSame(1, $code);
        $this->assertSame('EXTENSION_INVALID', json_decode($out,true)[ 'diagnostics' ][ 0 ][ 'code' ]);
        $this->assertSame('<?php return [1];', file_get_contents($this->directory . '/input.php'));
    }
}
