import { format, type Labels } from './labels';
import { Frame, Lines, usePreview } from './shared';
import { SPECS } from './specs';
import { crumbs, hostname, safeImageUrl } from './url';
import type { NetworkId, PreviewData, PreviewProps, RichResult } from './types';

function Site( { data, separator }: { data: PreviewData; separator: string } ) {
	const icon = safeImageUrl( data.faviconUrl );
	const host = hostname( data.url );
	return (
		<div className="uxsp-site">
			{ icon ? <img className="uxsp-favicon" src={ icon } alt="" /> : <span className="uxsp-favicon uxsp-placeholder" aria-hidden="true" /> }
			<span>
				<span className="uxsp-sitename">{ data.siteName || host }</span>
				<span className="uxsp-path">{ [ host, ...crumbs( data.url, data.breadcrumbs ) ].join( separator ) }</span>
			</span>
		</div>
	);
}

function Rich( { rich, labels }: { rich: RichResult; labels: Labels } ) {
	const { rating, product, faq, recipe, event } = rich;
	const best = rating?.best && rating.best > 0 ? rating.best : 5;
	const share = rating ? Math.min( 1, Math.max( 0, rating.value / best ) ) : 0;
	const availability = product?.availability;
	return (
		<div className="uxsp-rich">
			{ ( rating || product || recipe ) && (
				<div className="uxsp-facts">
					{ recipe && <span className="uxsp-fact">{ labels.recipe }</span> }
					{ rating && (
						<span className="uxsp-fact">
							<span className="uxsp-stars" role="img" aria-label={ format( labels.rating, { value: rating.value, best } ) }>
								<span aria-hidden="true">★★★★★</span>
								<span aria-hidden="true" className="uxsp-stars-on" style={ { width: share * 100 + '%' } }>★★★★★</span>
							</span>
							<span>{ rating.value }</span>
							{ rating.count !== undefined && <span>{ format( labels.reviews, { count: rating.count } ) }</span> }
						</span>
					) }
					{ product?.price && <span className="uxsp-fact">{ product.price }</span> }
					{ availability && <span className="uxsp-fact">{ labels[ availability ] }</span> }
					{ recipe?.time && <span className="uxsp-fact">{ recipe.time }</span> }
					{ recipe?.calories && <span className="uxsp-fact">{ recipe.calories }</span> }
				</div>
			) }
			{ faq && faq.length > 0 && (
				<ul className="uxsp-faq" aria-label={ labels.faq }>
					{ faq.slice( 0, 3 ).map( ( item, i ) => (
						<li key={ i }><span>{ item.question }</span><span className="uxsp-chevron" aria-hidden="true" /></li>
					) ) }
				</ul>
			) }
			{ event && event.length > 0 && (
				<ul className="uxsp-events" aria-label={ labels.events }>
					{ event.slice( 0, 3 ).map( ( item, i ) => (
						<li key={ i }><span>{ item.name }</span><span>{ [ item.date, item.place ].filter( Boolean ).join( ', ' ) }</span></li>
					) ) }
				</ul>
			) }
		</div>
	);
}

function SearchResult( props: PreviewProps & { id: NetworkId; name: keyof Labels; separator: string; rich?: boolean } ) {
	const { labels, measure, theme } = usePreview( props );
	const { data, id } = props;
	const spec = SPECS[ id ];
	const title = <Lines text={ data.title } spec={ spec.title } measure={ measure } className="uxsp-title" empty={ labels.no_title } />;
	return (
		<Frame id={ id } name={ labels[ props.name ] } labels={ labels } theme={ theme }>
			<div className="uxsp-result">
				{ id !== 'seznam' && <Site data={ data } separator={ props.separator } /> }
				{ title }
				{ id === 'seznam' && <div className="uxsp-path">{ [ hostname( data.url ), ...crumbs( data.url, data.breadcrumbs ) ].join( props.separator ) }</div> }
				<div className="uxsp-snippet">
					{ data.date && <span className="uxsp-date">{ data.date }</span> }
					<Lines text={ data.description } spec={ spec.description ?? spec.title } measure={ measure } className="uxsp-description" empty={ labels.no_description } keywords={ data.keywords } />
				</div>
				{ props.rich && data.rich && <Rich rich={ data.rich } labels={ labels } /> }
			</div>
		</Frame>
	);
}

export function GooglePreview( { device = 'desktop', ...props }: PreviewProps & { device?: 'desktop' | 'mobile' } ) {
	return <SearchResult { ...props } id={ `google-${ device }` } name={ `google_${ device }` } separator=" › " rich />;
}

export function SeznamPreview( props: PreviewProps ) {
	return <SearchResult { ...props } id="seznam" name="seznam" separator=" / " />;
}

export function BingPreview( props: PreviewProps ) {
	return <SearchResult { ...props } id="bing" name="bing" separator=" › " />;
}
