import React, { useState } from 'react';
import { Link, NavLink } from 'react-router-dom';
import { FontAwesomeIcon } from '@fortawesome/react-fontawesome';
import { faAngleDoubleLeft, faAngleDoubleRight, faCogs, faLayerGroup, faSignOutAlt } from '@fortawesome/free-solid-svg-icons';
import { useStoreState } from 'easy-peasy';
import { ApplicationStore } from '@/state';
import SearchContainer from '@/components/dashboard/search/SearchContainer';
import http from '@/api/http';
import SpinnerOverlay from '@/components/elements/SpinnerOverlay';
import Avatar from '@/components/Avatar';

export default () => {
    const name = useStoreState((state: ApplicationStore) => state.settings.data!.name);
    const rootAdmin = useStoreState((state: ApplicationStore) => state.user.data!.rootAdmin);
    const [loggingOut, setLoggingOut] = useState(false);
    const [folded, setFolded] = useState(() => {
        try { return localStorage.getItem('omcp.sidebar.folded') === '1'; } catch { return false; }
    });
    const toggle = () => {
        setFolded(!folded);
        try { localStorage.setItem('omcp.sidebar.folded', folded ? '0' : '1'); } catch { /* Storage is optional. */ }
    };
    const signOut = () => {
        setLoggingOut(true);
        http.post('/auth/logout').finally(() => window.location.assign('/'));
    };
    return (
        <nav className="omcp-navigation" aria-label="Main navigation" data-folded={folded}>
            <SpinnerOverlay visible={loggingOut} />
            <Link to="/" aria-label={name} className="omcp-brand">
                <img data-omcp-brand="" alt="" src={document.documentElement.dataset.omcpLogo || '/assets/svgs/omcp.svg'} />
                <span className="omcp-nav-label omcp-brand-name">{name}</span>
            </Link>
            <div className="omcp-nav-links">
                <SearchContainer />
                <NavLink to="/" exact aria-label="Dashboard" title="Dashboard"><FontAwesomeIcon icon={faLayerGroup} /><span className="omcp-nav-label">Dashboard</span></NavLink>
                {rootAdmin && <a href="/admin" aria-label="Administration" title="Administration"><FontAwesomeIcon icon={faCogs} /><span className="omcp-nav-label">Administration</span></a>}
                <NavLink to="/account" aria-label="Account settings" title="Account settings"><span className="flex w-5 h-5"><Avatar.User /></span><span className="omcp-nav-label">Account settings</span></NavLink>
                <button type="button" onClick={signOut} aria-label="Sign out" title="Sign out"><FontAwesomeIcon icon={faSignOutAlt} /><span className="omcp-nav-label">Sign out</span></button>
            </div>
            <button className="omcp-fold" type="button" onClick={toggle} aria-expanded={!folded} aria-label={folded ? 'Expand sidebar' : 'Collapse sidebar'}>
                <FontAwesomeIcon icon={folded ? faAngleDoubleRight : faAngleDoubleLeft} /><span className="omcp-nav-label">Collapse sidebar</span>
            </button>
        </nav>
    );
};
