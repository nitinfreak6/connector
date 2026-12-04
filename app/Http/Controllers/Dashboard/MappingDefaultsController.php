<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Services\MappingDefaultService;
use App\Services\SettingsService;
use Illuminate\Http\Request;

class MappingDefaultsController extends Controller
{
    public function __construct(
        private readonly MappingDefaultService $defaults,
        private readonly SettingsService $settings,
    ) {}

    public function index()
    {
        $types = array_filter(
            $this->defaults->types(),
            fn (string $type) => $this->settings->isMappingTypeEnabled($type)
        );

        return view('dashboard.settings.mapping-defaults', [
            'types'           => $types,
            'configured'      => $this->defaults->allConfigured(),
            'erpDisplayName'  => $this->settings->erpDisplayName(),
            'ecomDisplayName' => $this->settings->ecomDisplayName(),
        ]);
    }

    public function update(Request $request)
    {
        $input = $request->input('mapping_defaults', []);

        if (!is_array($input)) {
            return back()->with('error', 'Invalid mapping defaults payload.');
        }

        foreach ($this->defaults->types() as $type) {
            if (!$this->settings->isMappingTypeEnabled($type)) {
                continue;
            }

            $row = $input[$type] ?? [];
            if (!is_array($row)) {
                continue;
            }

            $this->defaults->save(
                $type,
                isset($row['erp']) ? (string) $row['erp'] : '',
                isset($row['ecom']) ? (string) $row['ecom'] : '',
            );
        }

        return redirect()
            ->route('dashboard.settings.mapping-defaults')
            ->with('success', 'Mapping defaults saved. Unmapped values will use these fallbacks for all accounts.');
    }
}
