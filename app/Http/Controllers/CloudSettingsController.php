<?php

namespace App\Http\Controllers;

use App\Domain\Cloud\CloudAgent;
use App\Domain\Cloud\CloudAgentException;
use Illuminate\Http\Request;

/** Settings > ReMoment Cloud (admin): connect this server to a cloud account, see it online, disconnect. */
class CloudSettingsController extends Controller
{
    public function index(CloudAgent $agent)
    {
        $status = $agent->status();

        return view('settings.cloud', [
            'status' => $status,
            'others' => $status['connected'] ?? false ? $agent->peers() : [],
            'cloudUrl' => (string) (old('cloud') ?: ($status['cloud'] ?? config('cloud.url'))),
        ]);
    }

    public function pair(Request $request, CloudAgent $agent)
    {
        $data = $request->validate([
            'cloud' => ['required', 'url:https,http', 'max:255'],
            'code' => ['required', 'string', 'max:32'],
        ]);

        try {
            $agent->pair($data['cloud'], $data['code']);
        } catch (CloudAgentException $e) {
            return back()->withErrors(['code' => $e->getMessage()])->withInput();
        }

        return back()->with('success', 'Connected. This server now shows up in your cloud account.');
    }

    public function unpair(CloudAgent $agent)
    {
        try {
            $agent->unpair();
        } catch (CloudAgentException $e) {
            return back()->withErrors(['code' => $e->getMessage()]);
        }

        return back()->with('success', 'Disconnected. Remove the server in the cloud as well if you do not want it listed there.');
    }
}
