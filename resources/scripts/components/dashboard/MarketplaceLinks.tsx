import React from 'react';
import useSWR from 'swr';
import http from '@/api/http';
import { Link } from 'react-router-dom';

interface DashboardLink { label: string; publisher: string; url: string }

export default () => {
    const { data } = useSWR<DashboardLink[]>('/api/client/omcp/dashboard-links', async (path: string) => (await http.get(path)).data.links);
    if (!data?.length) return null;
    return <nav aria-label="Extension links" className="omcp-addon-links">
        {data.map((item, i) => <Link key={i} to={item.url} title={item.publisher}>{item.label}</Link>)}
    </nav>;
};
