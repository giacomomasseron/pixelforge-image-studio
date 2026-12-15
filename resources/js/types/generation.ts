export type GenerationStatus = 'queued' | 'processing' | 'succeeded' | 'failed';

export type Generation = {
    id: string;
    status: GenerationStatus;
    prompt: string;
    size: string;
    quality: string;
    reference_images: string[];
    estimated_price_nanos: number;
    max_price_nanos: number;
    // What the user was actually charged: null while running, 0 when failed.
    price_nanos: number | null;
    tokens: {
        input_text: number;
        input_image: number;
        output: number;
        reasoning: number;
    } | null;
    image_url: string | null;
    image_expired: boolean;
    error_code: string | null;
    error_message: string | null;
    // Still in our own queue: Pixelforge hasn't accepted it yet.
    waiting_for_provider: boolean;
    created_at: string;
    completed_at: string | null;
};

export type GenerationPage = {
    data: Generation[];
    current_page: number;
    last_page: number;
    total: number;
    has_in_flight: boolean;
};

export type GenerationOptions = {
    sizes: string[];
    qualities: string[];
    max_prompt_characters: number;
    max_reference_images: number;
};

export type GenerationRequest = {
    prompt: string;
    size: string;
    quality: string;
    reference_images: string[];
};

type TokenRange = { min: number; expected: number; max: number };

export type CostEstimate = {
    estimated_price_nanos: number;
    min_price_nanos: number;
    max_price_nanos: number;
    markup_bps: number;
    rates: Record<string, string>;
    tokens: {
        input_text: TokenRange;
        input_image: number;
        output: number;
        reasoning: TokenRange;
    };
};

export type Credits = {
    balance_nanos: number;
    reserved_nanos: number;
    available_nanos: number;
};

export type LedgerEntry = {
    id: number;
    type: 'purchase' | 'welcome_bonus' | 'generation_charge';
    amount_nanos: number;
    generation_id: string | null;
    prompt: string | null;
    created_at: string;
};

export type ReportTotals = {
    generations: number;
    spend_nanos: number;
    provider_cost_nanos: number;
    profit_nanos: number;
};

export type ReportUser = ReportTotals & {
    // Null for an account that was deleted: its generations stay in the report.
    user_id: number | null;
    name: string;
    email: string;
};

export type ReportDay = ReportTotals & {
    date: string;
    users: ReportUser[];
    pixelforge_cost_nanos: number | null;
    matches_pixelforge: boolean | null;
};

export type AdminReport = {
    start_date: string;
    end_date: string;
    days: ReportDay[];
    users: ReportUser[];
    total: ReportTotals & {
        pixelforge_cost_nanos: number | null;
        matches_pixelforge: boolean | null;
    };
    pixelforge_available: boolean;
};
