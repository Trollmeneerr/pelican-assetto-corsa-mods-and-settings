<?php

namespace AcManager\Services;

use AcManager\Support\LooseJson;

/** Builds the list of installed cars, skins and tracks (with names and preview paths) from the server files. */
final class ModCatalog
{
    public function __construct(private WingsClient $wings) {}

    public function build(): array
    {
        return [
            'cars' => $this->cars(),
            'tracks' => $this->tracks(),
            'weather' => $this->weather(),
        ];
    }

    private function cars(): array
    {
        $ids = $this->wings->dirs('content/cars');
        $reads = $lists = [];
        foreach ($ids as $id) {
            $reads[$id] = "content/cars/$id/ui/ui_car.json";
            $lists[$id] = "content/cars/$id/skins";
        }
        $json = $this->wings->readMany($reads);
        $skinLists = $this->wings->listMany($lists);

        $cars = [];
        foreach ($ids as $id) {
            $ui = isset($json[$id]) ? LooseJson::decode($json[$id]) : [];
            $skins = [];
            foreach ($skinLists[$id] ?? [] as $item) {
                if (! WingsClient::isFile($item)) {
                    $skins[] = (string) $item['name'];
                }
            }
            sort($skins, SORT_NATURAL | SORT_FLAG_CASE);
            $cars[] = [
                'id' => $id,
                'name' => self::str($ui['name'] ?? '') ?: $id,
                'brand' => self::str($ui['brand'] ?? ''),
                'class' => self::str($ui['class'] ?? ''),
                'bhp' => self::str($ui['specs']['bhp'] ?? ''),
                'skins' => $skins,
                'badge' => "content/cars/$id/ui/badge.png",
            ];
        }

        return $cars;
    }

    /**
     * @param list<array<string,mixed>> $files
     * @return list<string>
     */
    private static function findAiSplines(array $files): array
    {
        $splines = [];
        $validNames = ['fast_lane.ai', 'fast_lane.aip', 'ideal_line.ai', 'pit_lane.ai'];
        foreach ($files as $f) {
            if (WingsClient::isFile($f)) {
                $name = strtolower((string) ($f['name'] ?? ''));
                if (in_array($name, $validNames, true)) {
                    $splines[] = (string) $f['name'];
                }
            }
        }

        return $splines;
    }

    private function tracks(): array
    {
        $ids = $this->wings->dirs('content/tracks');
        if (! $ids) {
            return [];
        }

        $rootLists = $uiLists = [];
        foreach ($ids as $id) {
            $rootLists[$id] = "content/tracks/$id";
            $uiLists[$id] = "content/tracks/$id/ui";
        }
        $rootContents = $this->wings->listMany($rootLists);
        $uiContents = $this->wings->listMany($uiLists);

        $layoutsOf = $reads = $aiDirs = [];
        $ignoredDirs = [
            'ui', 'ai', 'data', 'skins', 'extension', 'extensions',
            'texture', 'textures', 'animations', 'sfx', 'materials',
        ];

        foreach ($ids as $id) {
            $layouts = [];
            $trackItems = $rootContents[$id] ?? [];
            $uiItems = $uiContents[$id] ?? [];

            // 1. Inspect ui/ directory for layouts and base track
            foreach ($uiItems as $item) {
                if (WingsClient::isFile($item) && $item['name'] === 'ui_track.json') {
                    if (! in_array('', $layouts, true)) {
                        $layouts[] = '';
                    }
                } elseif (! WingsClient::isFile($item)) {
                    $lName = (string) $item['name'];
                    if (! in_array($lName, $layouts, true)) {
                        $layouts[] = $lName;
                    }
                }
            }

            // 2. Also inspect track root for subdirectories that are layouts (e.g. content/tracks/<track>/<layout>)
            foreach ($trackItems as $item) {
                if (! WingsClient::isFile($item)) {
                    $dName = (string) $item['name'];
                    if (! in_array(strtolower($dName), $ignoredDirs, true)) {
                        if (! in_array($dName, $layouts, true)) {
                            $layouts[] = $dName;
                        }
                    }
                }
            }

            $layoutsOf[$id] = $layouts ?: [''];

            // Always check central root AI folder: content/tracks/<track>/ai
            $aiDirs["$id|central"] = "content/tracks/$id/ai";

            foreach ($layoutsOf[$id] as $l) {
                $key = "$id|$l";
                $ui = $l === '' ? "content/tracks/$id/ui" : "content/tracks/$id/ui/$l";
                $reads[$key] = "$ui/ui_track.json";

                if ($l !== '') {
                    // In case ui_track.json is inside layout folder: content/tracks/<track>/<layout>/ui/ui_track.json
                    $reads["$id|$l|sub"] = "content/tracks/$id/$l/ui/ui_track.json";
                    // Layout-specific AI folder: content/tracks/<track>/<layout>/ai
                    $aiDirs["$id|$l|layout"] = "content/tracks/$id/$l/ai";
                    // Layout folder inside central AI: content/tracks/<track>/ai/<layout>
                    $aiDirs["$id|$l|central_sub"] = "content/tracks/$id/ai/$l";
                }
            }
        }

        $json = $this->wings->readMany($reads);
        $aiLists = $this->wings->listMany($aiDirs);

        $tracks = [];
        foreach ($ids as $id) {
            $centralSplines = self::findAiSplines($aiLists["$id|central"] ?? []);
            $layouts = [];
            $allLayoutSplines = [];

            // First pass: resolve splines for all non-empty layouts
            foreach ($layoutsOf[$id] as $l) {
                if ($l === '') {
                    continue;
                }
                $layoutSplines = self::findAiSplines($aiLists["$id|$l|layout"] ?? []);
                $centralSubSplines = self::findAiSplines($aiLists["$id|$l|central_sub"] ?? []);

                if ($layoutSplines) {
                    $allLayoutSplines[$l] = [
                        'source' => 'layout',
                        'path' => "content/tracks/$id/$l/ai",
                        'splines' => $layoutSplines,
                    ];
                } elseif ($centralSubSplines) {
                    $allLayoutSplines[$l] = [
                        'source' => 'layout_central',
                        'path' => "content/tracks/$id/ai/$l",
                        'splines' => $centralSubSplines,
                    ];
                }
            }

            // Second pass: build layout objects with fallback handling
            foreach ($layoutsOf[$id] as $l) {
                $key = "$id|$l";
                $ui = isset($json[$key]) ? LooseJson::decode($json[$key]) : [];
                $uiDir = $l === '' ? "content/tracks/$id/ui" : "content/tracks/$id/ui/$l";

                // Fallback to layout subfolder UI if present
                if ($l !== '' && empty($ui) && ! empty($json["$id|$l|sub"])) {
                    $ui = LooseJson::decode($json["$id|$l|sub"]);
                    $uiDir = "content/tracks/$id/$l/ui";
                }

                $hasAi = false;
                $aiSource = null;
                $aiPath = null;
                $aiSplines = [];

                if ($l !== '') {
                    // Check layout folder first, then central subfolder, then central root
                    if (isset($allLayoutSplines[$l])) {
                        $hasAi = true;
                        $aiSource = $allLayoutSplines[$l]['source'];
                        $aiPath = $allLayoutSplines[$l]['path'];
                        $aiSplines = $allLayoutSplines[$l]['splines'];
                    } elseif ($centralSplines) {
                        $hasAi = true;
                        $aiSource = 'central';
                        $aiPath = "content/tracks/$id/ai";
                        $aiSplines = $centralSplines;
                    }
                } else {
                    // Base track ($l === ''): check central root first
                    if ($centralSplines) {
                        $hasAi = true;
                        $aiSource = 'central';
                        $aiPath = "content/tracks/$id/ai";
                        $aiSplines = $centralSplines;
                    } elseif (! empty($allLayoutSplines)) {
                        // If no central AI folder, fallback to the first layout containing AI splines
                        $firstL = array_key_first($allLayoutSplines);
                        $hasAi = true;
                        $aiSource = $allLayoutSplines[$firstL]['source'];
                        $aiPath = $allLayoutSplines[$firstL]['path'];
                        $aiSplines = $allLayoutSplines[$firstL]['splines'];
                    }
                }

                $layouts[] = [
                    'id' => $l,
                    'name' => self::str($ui['name'] ?? '') ?: ($l !== '' ? $l : $id),
                    'length' => self::str($ui['length'] ?? ''),
                    'country' => self::str($ui['country'] ?? ''),
                    'city' => self::str($ui['city'] ?? ''),
                    'hasAi' => $hasAi,
                    'aiSource' => $aiSource,
                    'aiPath' => $aiPath,
                    'aiSplines' => $aiSplines,
                    'preview' => "$uiDir/preview.png",
                    'outline' => "$uiDir/outline.png",
                ];
            }

            $trackHasAi = false;
            foreach ($layouts as $lay) {
                if ($lay['hasAi']) {
                    $trackHasAi = true;
                    break;
                }
            }

            $tracks[] = [
                'id' => $id,
                'name' => count($layouts) === 1 ? $layouts[0]['name'] : ucwords(str_replace(['_', '-'], ' ', $id)),
                'hasAi' => $trackHasAi,
                'layouts' => $layouts,
            ];
        }

        return $tracks;
    }

    private function weather(): array
    {
        $ids = $this->wings->dirs('content/weather');
        if (! $ids) {
            return [];
        }

        $lists = [];
        foreach ($ids as $id) {
            $lists[$id] = "content/weather/$id";
        }
        $dirContents = $this->wings->listMany($lists);

        $weather = [];
        foreach ($ids as $id) {
            $files = $dirContents[$id] ?? [];
            $preview = null;
            foreach ($files as $f) {
                if (WingsClient::isFile($f)) {
                    $name = strtolower((string) ($f['name'] ?? ''));
                    if (in_array($name, ['preview.jpg', 'preview.png', 'preview.webp', 'preview.jpeg'], true)) {
                        $preview = "content/weather/$id/" . $f['name'];
                        break;
                    }
                }
            }

            $clean = ucwords(str_replace(['_', '-'], ' ', preg_replace('/^\d+[\s_-]+/', '', $id)));
            if ($clean === '') {
                $clean = $id;
            }

            $weather[] = [
                'id' => $id,
                'name' => $clean !== $id ? "$clean ($id)" : $clean,
                'raw_name' => $clean,
                'preview' => $preview,
            ];
        }

        return $weather;
    }

    private static function str(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
