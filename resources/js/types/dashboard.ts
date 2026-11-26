export type DashboardChartPoint = {
    key: string;
    label: string;
    tooltip_label: string;
    amount: string;
    transaction_count: number;
};

export type DashboardFilters = {
    period: 'today' | 'yesterday' | 'last_7_days' | 'last_30_days' | 'this_month' | 'last_month' | 'custom';
    start_date: string;
    end_date: string;
    shortcode_id: number | null;
};

export type DashboardShortcode = {
    id: number;
    name: string;
    shortcode: string;
    is_active: boolean;
};

export type DashboardAnalytics = {
    summary: {
        total_collections: string;
        total_transactions: number;
        average_transaction: string;
        active_shortcodes: number;
    };
    chart_grouping: 'hourly' | 'daily' | 'monthly';
    chart_points: DashboardChartPoint[];
    shortcode_collections: Array<{
        id: number;
        name: string;
        shortcode: string;
        transaction_count: number;
        total_collections: string;
        average_transaction: string;
    }>;
    recent_transactions: Array<{
        id: number;
        transaction_id: string;
        shortcode: { name: string; value: string };
        customer_name: string | null;
        amount: string;
        payment_time: string;
    }>;
    shortcodes: DashboardShortcode[];
};
