import { useEffect, useMemo, useState } from "react";
import { useDebouncedCallback } from "use-debounce";
import { useForm, router } from "@inertiajs/react";
import EmployeeTable from "./components/EmployeeTable";
import { Plus, Trash2, Users2, FileDown, KeyRound } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from "@/components/ui/select";
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogDescription,
    DialogFooter,
} from "@/components/ui/dialog";
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogMedia,
    AlertDialogTitle,
} from "@/components/ui/alert-dialog";
import EmployeeDetailDialog, {
    type Employee as EmployeeDetail,
} from "./components/EmployeeDetailDialog";
import Master from "@/Layout/Master";
import type { JobPosition } from "../Types/job-position";
import type { CompanyWithJobs } from "../Types/company";
import {
    Card,
    CardHeader,
    CardTitle,
    CardDescription,
    CardContent,
} from "@/components/ui/card";
import AppPagination from "@/Layout/Pagination";
import EmployeeFilters from "./components/EmployeeFilters";
import type { Paginated } from "../Types/job-position";
import EmployeeDetailsDrawer from "./components/EmployeeDetailsDrawer";
import { toast } from "sonner";
export interface Employee {
    id: number;
    name: string;
    email: string;
    expires_at: string | null;
    company: { id: number; name: string; logo_path: string } | null;
    job_position: JobPosition | null;
    total_folders: number;
    completed_folders: number;
    status: "not_started" | "in_progress" | "acknowledged";
}

interface Stats {
    total: number;
    acknowledged: number;
    in_progress: number;
    not_started: number;
}

interface Props {
    employees: Paginated<Employee>;
    companies: CompanyWithJobs[];
    stats: Stats;
    filters: {
        search?: string | null;
        company_id?: string | null;
        status?: string | null;
        per_page: number;
    };
}

function Employees({
    employees: initialEmployees,
    companies,
    stats,
    filters,
}: Props) {
    const [search, setSearch] = useState(filters.search ?? "");
    const [companyFilter, setCompanyFilter] = useState(
        filters.company_id ?? "all",
    );
    const [statusFilter, setStatusFilter] = useState(filters.status ?? "all");
    const [employees, setEmployees] = useState(initialEmployees);
    const [dialogOpen, setDialogOpen] = useState(false);
    const [editingEmployee, setEditingEmployee] = useState<Employee | null>(
        null,
    );
    const [deletingEmployee, setDeletingEmployee] = useState<Employee | null>(
        null,
    );
    const [resendingEmployee, setResendingEmployee] = useState<Employee | null>(
        null,
    );
    const [viewingEmployee, setViewingEmployee] =
        useState<EmployeeDetail | null>(null);
    const [drawerOpen, setDrawerOpen] = useState(false);

    useEffect(() => setEmployees(initialEmployees), [initialEmployees]);

    // Counts come from the server, so they cover every page, not just this one.
    const employeeStats = {
        total: stats.total,
        ongoing: stats.in_progress,
        acknowledged: stats.acknowledged,
        not_started: stats.not_started,
    };

    function StatCard({
        label,
        value,
        description,
    }: {
        label: string;
        value: number;
        description: string;
    }) {
        return (
            <>
                <Card className="">
                    <CardHeader className="flex items-center justify-between gap-3">
                        <CardTitle>{label}</CardTitle>

                        <CardDescription>{value}</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <p className="mt-1 text-[11px] text-muted-foreground">
                            {description}
                        </p>
                    </CardContent>
                </Card>
            </>
        );
    }

    function clearFilters() {
        setSearch("");
        setCompanyFilter("all");
        setStatusFilter("all");

        router.get(
            "/admin/users/employees",
            {},
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
            },
        );
    }
    const { data, setData, post, put, processing, errors, reset } = useForm({
        name: "",
        email: "",
        role: "employee",
        company_id: "",
        job_position_id: "",
    });

    const availablePositions = useMemo(() => {
        const company = companies.find((c) => String(c.id) === data.company_id);
        return company?.jobs ?? [];
    }, [data.company_id, companies]);

    function openCreate() {
        setEditingEmployee(null);
        reset();
        setData("role", "employee");
        setDialogOpen(true);
    }
    function openEdit(employee: Employee) {
        setEditingEmployee(employee);
        setData({
            name: employee.name,
            email: employee.email,
            role: "employee",
            company_id: employee.company ? String(employee.company.id) : "",
            job_position_id: employee.job_position
                ? String(employee.job_position.id)
                : "",
        });
        setDialogOpen(true);
    }
    function handleSubmit(e: React.FormEvent) {
        e.preventDefault();
        if (editingEmployee) {
            put(`/admin/users/${editingEmployee.id}`, {
                onSuccess: () => {
                    reset();
                    setDialogOpen(false);
                },
            });
        } else {
            post("/admin/users", {
                onSuccess: () => {
                    reset();
                    setDialogOpen(false);
                },
            });
        }
    }

    function handleDeleteConfirm() {
        if (deletingEmployee) {
            router.delete(`/admin/users/${deletingEmployee.id}`, {
                preserveScroll: true,
            });
            setDeletingEmployee(null);
        }
    }

    function handleResendConfirm() {
        if (!resendingEmployee) return;

        router.post(
            `/admin/users/${resendingEmployee.id}/resend-credentials`,
            {},
            {
                preserveScroll: true,
                onSuccess: (message) => {
                    toast.success(message.props.success, {
                        position: "top-center",
                    });
                },
                onError: (errors) => {
                    toast.error(
                        Object.values(errors)[0] ??
                            "Could not resend the credentials",
                        { position: "top-center" },
                    );
                },
                onFinish: () => setResendingEmployee(null),
            },
        );
    }

    const hasActiveFilters =
        search.trim() !== "" ||
        companyFilter !== "all" ||
        statusFilter !== "all";

    // Search, company, status and paging all live in the URL, so every control
    // sends all of them together. Otherwise changing one would reset the others.
    type Query = {
        search: string;
        company: string;
        status: string;
        page: number;
        perPage?: number;
    };

    function visit(q: Query) {
        router.get(
            "/admin/users/employees",
            {
                search: q.search.trim() || undefined,
                company_id: q.company !== "all" ? q.company : undefined,
                status: q.status !== "all" ? q.status : undefined,
                per_page: q.perPage ?? filters.per_page,
                page: q.page,
            },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
            },
        );
    }

    const handleSearch = useDebouncedCallback(
        (searchValue: string, companyValue: string, statusValue: string) => {
            visit({
                search: searchValue,
                company: companyValue,
                status: statusValue,
                page: 1,
            });
        },
        300,
    );

    const handleSearchChange = (value: string) => {
        setSearch(value);
        handleSearch(value, companyFilter, statusFilter);
    };

    const handleCompanyChange = (value: string) => {
        setCompanyFilter(value);
        visit({ search, company: value, status: statusFilter, page: 1 });
    };

    const handleStatusChange = (value: string) => {
        setStatusFilter(value);
        visit({ search, company: companyFilter, status: value, page: 1 });
    };

    const handlePageChange = (page: number) => {
        visit({
            search,
            company: companyFilter,
            status: statusFilter,
            page,
        });
    };

    const handlePerPageChange = (perPage: number) => {
        visit({
            search,
            company: companyFilter,
            status: statusFilter,
            page: 1,
            perPage,
        });
    };
    return (
        <>
            <div className="w-full space-y-6">
                <div className="flex items-start justify-between gap-4 border-b pb-5">
                    <div className="min-w-0">
                        <h1 className="text-xl font-semibold tracking-tight">
                            Employees
                        </h1>

                        <p className="mt-1 text-sm text-muted-foreground">
                            Manage employee accounts, assignments, and
                            orientation progress.
                        </p>
                    </div>

                    <div className="flex items-center gap-3">
                        <Button
                            asChild
                            className="shrink-0"
                            size="lg"
                            variant="secondary"
                            disabled={employees.data.length === 0}
                        >
                            <a href="/admin/users/employees/export">
                                <FileDown className="size-4" />
                                Export
                            </a>
                        </Button>
                        <Button
                            onClick={openCreate}
                            className="shrink-0"
                            size="lg"
                        >
                            <Plus className=" size-4" />
                            New Employee
                        </Button>
                    </div>
                </div>

                <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    <StatCard
                        label="Total Employees"
                        value={employeeStats.total}
                        description="All registered employees"
                    />

                    <StatCard
                        label="In Progress"
                        value={employeeStats.ongoing}
                        description="Currently completing orientation"
                    />

                    <StatCard
                        label="Acknowledged"
                        value={employeeStats.acknowledged}
                        description="Orientation completed"
                    />

                    <StatCard
                        label="Not Started"
                        value={employeeStats.not_started}
                        description="Awaiting orientation"
                    />
                </div>
                <EmployeeFilters
                    search={search}
                    onSearchChange={handleSearchChange}
                    companyFilter={companyFilter}
                    onCompanyChange={handleCompanyChange}
                    companies={companies}
                    statusFilter={statusFilter}
                    onStatusChange={handleStatusChange}
                    onClear={clearFilters}
                    hasActiveFilters={hasActiveFilters}
                />

                {employees.data.length === 0 ? (
                    <div className="flex flex-col items-center justify-center gap-3 rounded-xl border border-dashed py-20 text-center">
                        <div className="flex h-12 w-12 items-center justify-center rounded-full bg-muted">
                            <Users2 className="h-5 w-5 text-muted-foreground" />
                        </div>
                        <div>
                            <p className="text-sm font-medium">
                                {hasActiveFilters
                                    ? "No employees match your filters"
                                    : "No employees yet"}
                            </p>
                            <p className="text-xs text-muted-foreground">
                                {hasActiveFilters
                                    ? "Try changing or clearing the filters."
                                    : "Create one to get started."}
                            </p>
                        </div>
                    </div>
                ) : (
                    <div className="rounded-xl  ">
                        <EmployeeTable
                            employees={employees.data}
                            onView={(employee) => {
                                setViewingEmployee(employee);
                                setDrawerOpen(true);
                            }}
                            onEdit={openEdit}
                            onDelete={setDeletingEmployee}
                            onResendCredentials={setResendingEmployee}
                        />
                    </div>
                )}
            </div>
            <div className="pt-2">
                <AppPagination
                    from={employees.from}
                    to={employees.to}
                    total={employees.total}
                    currentPage={employees.current_page}
                    lastPage={employees.last_page}
                    perPage={employees.per_page}
                    onPrevious={employees.prev_page_url}
                    onNext={employees.next_page_url}
                    onPageChange={handlePageChange}
                    onPerPageChange={handlePerPageChange}
                />
            </div>

            <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            {editingEmployee ? "Edit Employee" : "New Employee"}
                        </DialogTitle>
                        <DialogDescription>
                            {editingEmployee
                                ? "Update the employee details below."
                                : "Access expires 2 days after the account is created."}
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={handleSubmit} className="space-y-4">
                        <div className="space-y-1.5">
                            <Label htmlFor="name">Full name</Label>
                            <Input
                                id="name"
                                value={data.name}
                                onChange={(e) =>
                                    setData("name", e.target.value)
                                }
                                placeholder="Juan Dela Cruz"
                                autoFocus
                            />
                            {errors.name && (
                                <p className="text-sm text-destructive">
                                    {errors.name}
                                </p>
                            )}
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="email">Email</Label>
                            <Input
                                id="email"
                                type="email"
                                value={data.email}
                                onChange={(e) =>
                                    setData("email", e.target.value)
                                }
                                placeholder="employee@company.com"
                            />
                            {errors.email && (
                                <p className="text-sm text-destructive">
                                    {errors.email}
                                </p>
                            )}
                        </div>

                        <div className="space-y-1.5">
                            <Label>Company</Label>
                            <Select
                                value={data.company_id}
                                onValueChange={(val) => {
                                    setData("company_id", val);
                                    setData("job_position_id", "");
                                }}
                            >
                                <SelectTrigger className="w-full">
                                    <SelectValue placeholder="Select a company" />
                                </SelectTrigger>
                                <SelectContent position="popper">
                                    {companies.map((company) => (
                                        <SelectItem
                                            key={company.id}
                                            value={String(company.id)}
                                        >
                                            {company.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            {errors.company_id && (
                                <p className="text-sm text-destructive">
                                    {errors.company_id}
                                </p>
                            )}
                        </div>

                        <div className="space-y-1.5">
                            <Label>Job position</Label>
                            <Select
                                value={data.job_position_id}
                                onValueChange={(val) =>
                                    setData("job_position_id", val)
                                }
                                disabled={!data.company_id}
                            >
                                <SelectTrigger className="w-full">
                                    <SelectValue
                                        placeholder={
                                            data.company_id
                                                ? "Select a position"
                                                : "Select a company first"
                                        }
                                    />
                                </SelectTrigger>
                                <SelectContent position="popper">
                                    {availablePositions.length === 0 ? (
                                        <div className="px-3 py-6 text-center">
                                            <p className="text-sm font-medium text-foreground">
                                                No job positions available
                                            </p>
                                            <p className="mt-1 text-xs text-muted-foreground">
                                                Make sure the job position has a
                                                JD/document uploaded.
                                            </p>
                                        </div>
                                    ) : (
                                        availablePositions.map((position) => (
                                            <SelectItem
                                                key={position.id}
                                                value={String(position.id)}
                                            >
                                                {position.name}
                                            </SelectItem>
                                        ))
                                    )}
                                </SelectContent>
                            </Select>
                            {errors.job_position_id && (
                                <p className="text-sm text-destructive">
                                    {errors.job_position_id}
                                </p>
                            )}
                        </div>

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setDialogOpen(false)}
                                className="cursor-pointer"
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                disabled={processing}
                                className="cursor-pointer"
                            >
                                {processing
                                    ? "Saving..."
                                    : editingEmployee
                                      ? "Save Changes"
                                      : "Create Employee"}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <AlertDialog
                open={!!deletingEmployee}
                onOpenChange={(o) => !o && setDeletingEmployee(null)}
            >
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogMedia className="bg-destructive/10 text-destructive dark:bg-destructive/20 dark:text-destructive">
                            <Trash2 />
                        </AlertDialogMedia>
                        <AlertDialogTitle>Delete Account?</AlertDialogTitle>
                        <AlertDialogDescription>
                            This will permanently delete this employee's account
                            and all their orientation progress records. This
                            action cannot be undone.
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>Cancel</AlertDialogCancel>
                        <AlertDialogAction
                            variant="destructive"
                            onClick={handleDeleteConfirm}
                            className=""
                        >
                            Delete
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>

            <AlertDialog
                open={!!resendingEmployee}
                onOpenChange={(o) => !o && setResendingEmployee(null)}
            >
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogMedia>
                            <KeyRound />
                        </AlertDialogMedia>
                        <AlertDialogTitle>Resend credentials?</AlertDialogTitle>
                        <AlertDialogDescription>
                            A new password will be generated and e-mailed to{" "}
                            {resendingEmployee?.email}. Their current password
                            will stop working, and their access will be extended
                            to 2 days from now.
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>Cancel</AlertDialogCancel>
                        <AlertDialogAction onClick={handleResendConfirm}>
                            Send credentials
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>

            {/* <EmployeeDetailDialog
                employee={viewingEmployee}
                onClose={() => setViewingEmployee(null)}
            /> */}
            <EmployeeDetailsDrawer
                employee={viewingEmployee}
                open={drawerOpen}
                onOpenChange={setDrawerOpen}
            />
        </>
    );
}

Employees.layout = (page: React.ReactNode) => <Master>{page}</Master>;

export default Employees;
