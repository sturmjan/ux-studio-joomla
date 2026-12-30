/** Connected accounts and public sources: the list, adding by address and signing in through UX1 Network app. */
import { useState } from 'react';
import { useMutation, useQuery, type UseQueryResult } from '@tanstack/react-query';
import { Plug, Plus, Trash2 } from 'lucide-react';
import { api, queryClient } from '../../app/api';
import { createT, formatDate } from '../../app/i18n';
import { confirm, pushToast } from '../../app/ui';

const { t } = createT( 'instagram-feed' );

export interface Source {
	key: string;
	network: string;
	kind: string;
	ref: string;
	username: string;
	name: string;
	label: string;
	url: string;
	posts: number;
	synced_at: string;
	expires_at: number;
	error: string;
}

/** Product names are not translated. */
export const NETWORKS: Record< string, string > = {
	instagram: 'Instagram',
	facebook: 'Facebook',
	youtube: 'YouTube',
	pinterest: 'Pinterest',
	tiktok: 'TikTok',
	linkedin: 'LinkedIn',
};

const BY_URL: Record< string, string > = {
	youtube: 'https://www.youtube.com/@channel',
	pinterest: 'https://www.pinterest.com/name/board/',
};

export function useSources(): UseQueryResult< Source[] > {
	return useQuery( {
		queryKey: [ 'instagram-feed', 'sources' ],
		queryFn: async () => {
			const answer = await api.get< { items: Source[] } >( 'instagram-feed/sources' );
			return answer.items.map( ( s ) => ( { ...s, label: s.username || s.name || s.ref || NETWORKS[ s.network ] || s.key } ) );
		},
	} );
}

const refresh = (): void => {
	void queryClient.invalidateQueries( { queryKey: [ 'instagram-feed' ] } );
};

/** A YouTube or Pinterest address is all it takes; the other networks are signed in. */
export function AddSource(): JSX.Element {
	const [ network, setNetwork ] = useState( 'youtube' );
	const [ address, setAddress ] = useState( '' );
	const add = useMutation( {
		mutationFn: () => api.post( 'instagram-feed/sources', { network, address } ),
		onSuccess: () => {
			setAddress( '' );
			pushToast( 'success', t( 'The source was added.' ) );
			refresh();
		},
	} );

	return (
		<div className="uxs-social-add">
			<select className="uxs-input" value={ network } aria-label={ t( 'Social network' ) } onChange={ ( e ) => setNetwork( e.target.value ) }>
				{ Object.keys( BY_URL ).map( ( key ) => (
					<option key={ key } value={ key }>{ NETWORKS[ key ] }</option>
				) ) }
			</select>
			<input
				type="text"
				className="uxs-input"
				value={ address }
				placeholder={ BY_URL[ network ] }
				aria-label={ t( 'Address of the channel, profile or board' ) }
				onChange={ ( e ) => setAddress( e.target.value ) }
				onKeyDown={ ( e ) => {
					if ( e.key === 'Enter' && address.trim() ) {
						e.preventDefault();
						add.mutate();
					}
				} }
			/>
			<button type="button" className="uxs-btn" disabled={ add.isPending || ! address.trim() } onClick={ () => add.mutate() }>
				<Plus size={ 14 } aria-hidden="true" /> { add.isPending ? t( 'Reading…' ) : t( 'Add' ) }
			</button>
			{ add.isError ? <p className="uxs-form__help" role="alert">{ add.error.message }</p> : null }
		</div>
	);
}

/** Every network besides Instagram on the Sources tab. */
export function OtherSources( { caActive, canAdmin }: { caActive: boolean; canAdmin: boolean } ): JSX.Element {
	const { data = [] } = useSources();
	const remove = useMutation( {
		mutationFn: ( key: string ) => api.post( `instagram-feed/sources/${ key }/delete` ),
		onSuccess: refresh,
		onError: ( e: Error ) => pushToast( 'error', e.message ),
	} );
	const connect = useMutation( {
		mutationFn: ( network: string ) => api.post< { auth_url: string } >( 'instagram-feed/sources/connect', { network } ),
		onSuccess: ( result ) => {
			window.location.href = result.auth_url;
		},
		onError: ( e: Error ) => pushToast( 'error', e.message ),
	} );
	const others = data.filter( ( source ) => source.network !== 'instagram' );

	return (
		<>
			{ canAdmin ? (
				<>
					<h3 className="uxs-section-title">{ t( 'YouTube and Pinterest' ) }</h3>
					<p className="uxs-form__help">{ t( 'Paste the address of a public channel, playlist, profile or board. No sign-in is needed.' ) }</p>
					<AddSource />

					<h3 className="uxs-section-title">{ t( 'Facebook, TikTok and LinkedIn' ) }</h3>
					<p className="uxs-form__help">{ t( 'Sign in through UX1 Network app. Facebook shows pages you manage, LinkedIn company pages you administer. LinkedIn asks you to sign in again about every two months.' ) }</p>
					<div className="uxs-actions">
						{ [ 'facebook', 'tiktok', 'linkedin' ].map( ( network ) => (
							<button type="button" key={ network } className="uxs-btn" disabled={ ! caActive || connect.isPending } onClick={ () => connect.mutate( network ) }>
								<Plug size={ 14 } aria-hidden="true" /> { NETWORKS[ network ] }
							</button>
						) ) }
					</div>
				</>
			) : null }

			{ others.length ? (
				<div className="uxs-table-wrap uxs-scroll-x">
					<table className="uxs-table">
						<thead>
							<tr>
								<th>{ t( 'Social network' ) }</th>
								<th>{ t( 'Name' ) }</th>
								<th>{ t( 'Posts' ) }</th>
								<th>{ t( 'Read' ) }</th>
								<th />
							</tr>
						</thead>
						<tbody>
							{ others.map( ( source ) => (
								<tr key={ source.key }>
									<td>{ NETWORKS[ source.network ] }</td>
									<td>
										{ source.url ? <a href={ source.url } target="_blank" rel="noopener noreferrer">{ source.label }</a> : source.label }
										{ source.error ? <p className="uxs-form__help">{ source.error }</p> : null }
									</td>
									<td>{ source.posts }</td>
									<td>{ formatDate( source.synced_at ) }</td>
									<td>
										{ canAdmin ? (
											<button
												type="button"
												className="uxs-btn uxs-btn--small uxs-btn--danger"
												disabled={ remove.isPending }
												aria-label={ t( 'Remove {name}', { name: source.label } ) }
												title={ t( 'Remove {name}', { name: source.label } ) }
												onClick={ () =>
													void confirm( { message: t( 'Remove this source? Its cached posts and images are deleted.' ), danger: true, confirmLabel: t( 'Remove' ) } ).then( ( ok ) => ok && remove.mutate( source.key ) )
												}
											>
												<Trash2 size={ 14 } aria-hidden="true" />
											</button>
										) : null }
									</td>
								</tr>
							) ) }
						</tbody>
					</table>
				</div>
			) : null }
		</>
	);
}
