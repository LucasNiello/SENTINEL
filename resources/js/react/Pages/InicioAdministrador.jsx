import Workspace from '../Layouts/Workspace';
import PainelFinanceiro from '../Components/PainelFinanceiro';

// 08/12 (Lucas): o painel da Administração: o dinheiro do HarasVet e a equipe. Não há chat com o agente neste perfil.
export default function InicioAdministrador({ financeiro, equipe }) {
    return <Workspace titulo="Administração">
        <header className="page-header cad-cabecalho">
            <p className="eyebrow">Administração</p>
            <h1>Painel</h1>
        </header>
        <PainelFinanceiro financeiro={financeiro} caminho="/agente?" />
        <h2>Equipe</h2>
        <dl className="pg-grade pg-4">
            <div className="pg-bloco"><dt>Colaboradores ativos</dt><dd>{equipe.ativos}</dd><p>{equipe.desligados} desligados</p></div>
            <div className="pg-bloco"><dt>Supervisores sem PIN</dt><dd>{equipe.sem_pin}</dd><p>não conseguem autorizar</p></div>
            <div className="pg-bloco"><dt>Senha provisória</dt><dd>{equipe.senha_provisoria}</dd><p>ainda não trocada</p></div>
            <div className="pg-bloco"><dt>Gerenciar</dt><dd><a className="botao" href="/colaboradores">Colaboradores</a></dd><p>cadastro, PIN e excluídos</p></div>
        </dl>
        <section className="pg-bloco" aria-label="Equipe por setor"><table className="pg-tabela">
            <thead><tr><th scope="col">Setor</th><th scope="col" className="num">Pessoas</th><th scope="col">Supervisores</th></tr></thead>
            <tbody>{equipe.setores.map(s => <tr key={s.rotulo}><td>{s.rotulo}</td><td className="num">{s.pessoas}</td><td>{s.supervisores || '—'}</td></tr>)}</tbody>
        </table></section>
    </Workspace>;
}
