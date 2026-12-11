<?php

namespace App\Http\Controllers;

use App\Models\Report;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    public function index(Request $request): View
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'in:All,Pending,In Progress,Resolved,Rejected'],
        ]);

        $query = Report::query();

        $search = trim((string) ($validated['search'] ?? ''));
        $status = $validated['status'] ?? 'All';

        if ($search !== '') {
            $query->where(function ($query) use ($search) {
                $query->where('title', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('location', 'like', "%{$search}%")
                    ->orWhere('category', 'like', "%{$search}%");
            });
        }

        if ($status !== 'All' && $status !== null) {
            $query->where('status', $status);
        }

        $reports = $query
            ->latest('created_at')
            ->paginate(10)
            ->appends([
                'search' => $search !== '' ? $search : null,
                'status' => $status !== 'All' ? $status : null,
            ]);

        return view('reports.index', [
            'reports' => $reports,
            'search' => $search,
            'status' => $status,
        ]);
    }

    public function create(): View
    {
        return view('reports.form', [
            'report' => new Report,
            'heading' => 'Submit a community report',
            'submitLabel' => 'Submit report',
            'editing' => false,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate($this->reportRules());
        $validated['status'] = 'Pending';
        $validated['priority'] = 'Normal';

        Report::query()->create($validated);

        return redirect()
            ->route('reports.index')
            ->with('success', 'Your report has been submitted.');
    }

    public function edit(Report $report): View
    {
        return view('reports.form', [
            'report' => $report,
            'heading' => 'Edit community report',
            'submitLabel' => 'Save changes',
            'editing' => true,
        ]);
    }

    public function update(Request $request, Report $report): RedirectResponse
    {
        $validated = $request->validate($this->reportRules(true));
        $report->update($validated);

        return redirect()
            ->route('reports.index')
            ->with('success', 'The report has been updated.');
    }

    public function destroy(Report $report): RedirectResponse
    {
        $report->delete();

        return redirect()
            ->route('reports.index')
            ->with('success', 'The report has been deleted.');
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function reportRules(bool $editing = false): array
    {
        $rules = [
            'title' => ['required', 'string', 'max:180'],
            'description' => ['required', 'string', 'max:5000'],
            'category' => ['required', 'string', 'max:80'],
            'location' => ['required', 'string', 'max:255'],
        ];

        if ($editing) {
            $rules['status'] = ['required', 'string', 'in:Pending,In Progress,Resolved,Rejected'];
            $rules['priority'] = ['required', 'string', 'in:Normal,Medium,High'];
        }

        return $rules;
    }
}
