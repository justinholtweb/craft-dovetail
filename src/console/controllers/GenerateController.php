<?php

namespace justinholtweb\dovetail\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use craft\helpers\FileHelper;
use justinholtweb\dovetail\Plugin;
use yii\console\ExitCode;

/**
 * Generates code from the published contract.
 *
 *     php craft dovetail/generate rust --output=../site-rs/src/models/dovetail.rs
 *     php craft dovetail/generate go --output=../site-go/models/dovetail/dovetail.go
 */
class GenerateController extends Controller
{
    public $defaultAction = 'index';

    /** A file, or a directory to write the default file name into. stdout when omitted. */
    public ?string $output = null;

    /** Generate from the live model instead of the published contract. */
    public bool $draft = false;

    /** Exit 1 if the file at --output differs from what would be generated. For CI. */
    public bool $check = false;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['output', 'draft', 'check']);
    }

    /**
     * @param string $language rust (recommended) or go.
     */
    public function actionIndex(string $language = 'rust'): int
    {
        $plugin = Plugin::getInstance();

        try {
            $generator = $plugin->generators->get($language);
        } catch (\InvalidArgumentException $e) {
            $this->stderr($e->getMessage() . "\n", Console::FG_RED);
            return ExitCode::USAGE;
        }

        $contract = $this->draft ? $plugin->contracts->draft() : $plugin->contracts->published();
        if ($contract === null) {
            $this->stderr("Nothing published yet. Run dovetail/contract/publish, or pass --draft.\n", Console::FG_RED);
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $code = $generator->generate($contract);

        if ($this->output === null) {
            $this->stdout($code);
            return ExitCode::OK;
        }

        $path = is_dir($this->output) ? rtrim($this->output, '/') . '/' . $generator->fileName() : $this->output;

        if ($this->check) {
            if (!is_file($path) || file_get_contents($path) !== $code) {
                $this->stderr("{$path} is out of date with contract {$contract->shortHash()}.\n", Console::FG_RED);
                return ExitCode::UNSPECIFIED_ERROR;
            }
            $this->stdout("{$path} is current.\n", Console::FG_GREEN);
            return ExitCode::OK;
        }

        FileHelper::createDirectory(dirname($path));
        file_put_contents($path, $code);
        $this->stdout("Wrote {$path} (contract {$contract->shortHash()}).\n", Console::FG_GREEN);

        return ExitCode::OK;
    }
}
