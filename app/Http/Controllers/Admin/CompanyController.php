<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Document;
use App\Models\Slide;
use App\Support\AuditLogger;
use App\Support\StoredFiles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class CompanyController extends Controller
{
    public function index(): Response
    {
        $companies = Company::withCount(["users", "jobs"])
            ->latest()
            ->get();

        return Inertia::render("Admin/Companies/Index", [
            "companies" => $companies
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            "name" => ["required", "string", "max:255"],
            "logo_path" => ["nullable", "image", "max:3048"],
            "header_theme" => ["required", "string"]
        ]);

        $logoPath = null;
        if ($request->hasFile("logo_path")) {
            $logoPath = $request->file("logo_path")
                ->store("logos", "public");
        }

        $company = Company::create([
            "name" => $validated["name"],
            "logo_path" => $logoPath,
            "header_theme" => $validated["header_theme"]
        ]);

        AuditLogger::record(
            "created",
            "Created company \"{$company->name}\"",
            $company,
            [],
            $company->only(["name", "header_theme"])
        );

        return back()->with("success", "Company created successfully");
    }

    public function update(Request $request, Company $company): RedirectResponse
    {
        $validated = $request->validate([
            "name" => ["required", "string", "max:255"],
            "logo_path" => ["nullable", "image", "max:3048"],
            "header_theme" => ["required", "string"]
        ]);

        $oldValues = $company->only(["name", "header_theme"]);
        $logoPath = $company->logo_path;

        if ($request->hasFile("logo_path")) {
            if ($logoPath) {
                Storage::disk("public")->delete($logoPath);
            }

            $logoPath = $request->file("logo_path")->store("logos", "public");
        }

        $company->update([
            "name" => $validated["name"],
            "logo_path" => $logoPath,
            "header_theme" => $validated["header_theme"]
        ]);

        AuditLogger::record(
            "updated",
            "Updated company \"{$company->name}\"",
            $company,
            $oldValues,
            $company->only(["name", "header_theme"])
        );

        return back()->with("success", "Company updated successfully");
    }

    public function destroy(Company $company): RedirectResponse
    {
        $employeeCount = $company->users()->count();

        if ($employeeCount > 0) {
            return back()->withErrors([
                "error" => "Cannot delete \"{$company->name}\" while it still has {$employeeCount} assigned "
                    . str("employee")->plural($employeeCount)
                    . ". Reassign or delete those employee first"
            ]);
        }

        $filePaths = Slide::whereIn("folder_id", $company->folders()->select("id"))
            ->pluck("file_path")
            ->merge(Document::where("company_id", $company->id)->pluck("file_path"))
            ->push($company->logo_path);

        AuditLogger::record(
            "deleted",
            "Deleted company \"{$company->name}\"",
            $company
        );

        $company->delete();

        StoredFiles::deletePublic($filePaths);

        return back()->with("success", "Company deleted successfully");
    }
}