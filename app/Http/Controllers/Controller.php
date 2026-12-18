<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

abstract class Controller
{
    protected function paged(Builder $query, Request $request)
    {
        $per = max(1, min((int) $request->input('per_page', 25), 200));
        return $query->paginate($per)->withQueryString();
    }

    protected function ok(mixed $data = null, string $message = 'OK', int $status = 200)
    {
        return response()->json(['status' => 'success', 'message' => $message, 'data' => $data], $status);
    }

    /** Stream any query as CSV without loading it all in memory. */
    protected function csv(string $filename, array $headers, Builder $query, callable $row): StreamedResponse
    {
        return response()->streamDownload(function () use ($headers, $query, $row) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $headers);
            $query->chunkById(1000, function ($items) use ($out, $row) {
                foreach ($items as $item) {
                    fputcsv($out, $row($item));
                }
            });
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }
}
