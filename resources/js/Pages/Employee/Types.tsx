export enum OnboardingStep {
    Welcome,
    Modules,
    Guidelines,
}

export type OnboardingUser = {
    name: string;
    jobPosition: string | null;
    companyName: string | null;
    jd_path: string | null;
    signed_jd_submitted: boolean;
};