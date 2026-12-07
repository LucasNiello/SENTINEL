import Workspace from '../Layouts/Workspace';
import Aviso from '../Components/ui/Aviso';

// 03/12: o perfil Administrador (ADM, RH e contabilidade) ainda não tem módulo próprio nem chat com o agente.
export default function InicioAdministrador() {
    return <Workspace titulo="Administração">
        <header className="page-header">
            <p className="eyebrow">Administração</p>
            <h1>Início</h1>
        </header>
        <Aviso tipo="atencao" titulo="Em desenvolvimento">O espaço da Administração ainda está sendo construído. Por enquanto, gerencie a equipe em Colaboradores.</Aviso>
        <p><a className="botao botao--primario" href="/colaboradores">Abrir Colaboradores</a></p>
    </Workspace>;
}
