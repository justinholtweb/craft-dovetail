<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail\Http\Controllers;

use CraftCms\Cms\Http\Responses\CpScreenResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use JustinHoltWeb\Dovetail\Generators\GeneratorInterface;
use JustinHoltWeb\Dovetail\Plugin;
use JustinHoltWeb\Dovetail\Services\Contracts;
use JustinHoltWeb\Dovetail\Services\Generators;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\t;

/**
 * Generated code, to read in the CP or download.
 *
 * Code comes from the published contract, because that's what the tables hold. `?draft=1` shows
 * what the next publish would generate.
 */
class CodeController
{
    public function index(Request $request, Generators $generators, Contracts $contracts, ?string $language = null): CpScreenResponse
    {
        $settings = Plugin::settings();
        $language ??= (string) $settings->defaultLanguage;
        $draft = $request->boolean('draft');
        $generator = $this->generator($generators, $language);
        $contract = $draft ? $contracts->draft() : $contracts->published();

        $languages = [];
        foreach ($generators->all() as $handle => $class) {
            /** @var class-string<GeneratorInterface> $class */
            $languages[$handle] = $class::displayName();
        }

        return new CpScreenResponse()
            ->title(t('Code', category: 'dovetail'))
            ->contentTemplate('dovetail/_code', [
                'language' => $language,
                'languages' => $languages,
                'fileName' => $generator->fileName(),
                'contract' => $contract,
                'draft' => $draft,
                'code' => $contract !== null ? $generator->generate($contract) : null,
                'drifted' => $contracts->isDrifted(),
                'settings' => $settings,
            ]);
    }

    public function download(Request $request, Generators $generators, Contracts $contracts, string $language): Response
    {
        $generator = $this->generator($generators, $language);
        $contract = $request->boolean('draft') ? $contracts->draft() : $contracts->published();
        abort_if($contract === null, 404, 'Nothing has been published yet.');

        return response($generator->generate($contract), 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.$generator->fileName().'"',
        ]);
    }

    private function generator(Generators $generators, string $language): GeneratorInterface
    {
        try {
            return $generators->get($language);
        } catch (InvalidArgumentException) {
            abort(404);
        }
    }
}
