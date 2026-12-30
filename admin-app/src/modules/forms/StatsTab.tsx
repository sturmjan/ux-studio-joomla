/** Statistics of one form: views, started and submitted per day. The server keeps only daily totals. */
import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api } from '../../app/api';
import { createT, intlLocale } from '../../app/i18n';
import { Loading } from '../../app/ui';

const { t } = createT( 'forms' );

interface Totals {
	views: number;
	starts: number;
	submissions: number;
}

interface FormStats {
	days: number;
	totals: Totals;
	daily: ( Totals & { day: string } )[];
}

const PERIODS = [ 7, 30, 90, 365 ];

/** A day of the server (YYYY-MM-DD, UTC) as a date only, the same in every time zone of the browser. */
const formatDay = ( day: string ): string => new Intl.DateTimeFormat( intlLocale(), { dateStyle: 'medium', timeZone: 'UTC' } ).format( new Date( `${ day }T00:00:00Z` ) );

const share = ( part: number, whole: number ): string => ( whole > 0 ? `${ Math.min( 100, Math.round( ( part / whole ) * 100 ) ) } %` : '-' );

export function StatsTab( { formId }: { formId: number } ): JSX.Element {
	const [ days, setDays ] = useState( 30 );
	const query = useQuery( {
		queryKey: [ 'forms', 'statistics', formId, days ],
		queryFn: () => api.get< FormStats >( `forms/form/${ formId }/statistics`, { days } ),
		staleTime: 0,
	} );

	if ( query.isError ) {
		return <p role="alert">{ query.error.message }</p>;
	}
	if ( ! query.data ) {
		return <Loading />;
	}

	const { totals, daily } = query.data;
	const tiles: [ string, string | number ][] = [
		[ t( 'Views' ), totals.views ],
		[ t( 'Started' ), totals.starts ],
		[ t( 'Submissions' ), totals.submissions ],
		[ t( 'Completion of started' ), share( totals.submissions, totals.starts ) ],
	];
	const chart = ( title: string, key: keyof Totals ): JSX.Element => {
		const most = Math.max( 1, ...daily.map( ( d ) => d[ key ] ) );
		return (
			<figure className="uxs-fb-chart">
				<figcaption>{ title }</figcaption>
				<div role="img" aria-label={ `${ title }: ${ totals[ key ] }` }>
					{ daily.map( ( d ) => (
						<span key={ d.day } title={ `${ formatDay( d.day ) }: ${ d[ key ] }` }>
							<i style={ { height: `${ ( d[ key ] / most ) * 100 }%` } } />
						</span>
					) ) }
				</div>
			</figure>
		);
	};

	return (
		<>
			<div className="uxs-actions" style={ { marginBottom: 'var(--uxs-sp-3)' } }>
				<label htmlFor="uxs-form-stats-period">{ t( 'Period' ) }</label>
				<select id="uxs-form-stats-period" value={ days } onChange={ ( e ) => setDays( Number( e.target.value ) ) }>
					{ PERIODS.map( ( p ) => (
						<option key={ p } value={ p }>
							{ t( 'Last {n} days', { n: p } ) }
						</option>
					) ) }
				</select>
			</div>
			<p className="uxs-muted">{ t( 'Anonymous daily totals only: no cookies, and no IP address is kept with the statistics. The request limit holds a keyed hash of the address temporarily. Bots and signed-in editors are not counted.' ) }</p>
			{ totals.views + totals.starts + totals.submissions === 0 ? (
				<p>{ t( 'No data yet. Publish the form and open it as a signed-out visitor.' ) }</p>
			) : (
				<>
					<div className="uxs-cards">
						{ tiles.map( ( [ label, value ] ) => (
							<div key={ label } className="uxs-card">
								<span className="uxs-card__label">{ label }</span>
								<span className="uxs-card__num">{ value }</span>
							</div>
						) ) }
					</div>
					{ chart( t( 'Views per day' ), 'views' ) }
					{ chart( t( 'Submissions per day' ), 'submissions' ) }
				</>
			) }
		</>
	);
}
